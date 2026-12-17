<?php

namespace App\Services\Marketing;

use App\Enums\CampaignStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\SkipReason;
use App\Jobs\ProcessCampaign;
use App\Mail\MarketingEmail;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\MarketingMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Marketing\Drivers\DriverRegistry;
use App\Services\Marketing\Sms\DltTemplates;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * A campaign's life: scheduled from a draft, started when due (the
 * audience is fixed then, one message per person), sent at a throttled
 * pace with the rules checked before each message, and finished when no
 * message is left waiting. Cancelling skips what has not been sent.
 * Every step is safe to repeat after a crash.
 */
class CampaignManager
{
    public function __construct(
        private AudienceResolver $audiences,
        private SendingRules $rules,
        private MessageSender $sender,
        private DriverRegistry $drivers,
        private TemplateRenderer $renderer,
        private AuditLogger $audit,
        private DltTemplates $dlt,
    ) {}

    /**
     * What stops a campaign from being sent.
     *
     * @return list<string>
     */
    public function problems(Campaign $campaign): array
    {
        $template = $campaign->template;
        $segment = $campaign->segment;

        return array_values(array_filter([
            $template === null || ! $template->is_active ? 'The template is missing or switched off.' : null,
            $template !== null && $template->channel !== $campaign->channel ? 'The template is for '.$template->channel->getLabel().', not '.$campaign->channel->getLabel().'.' : null,
            $template !== null && $template->purpose !== $campaign->purpose ? 'The template is a '.mb_strtolower($template->purpose->getLabel()).' message; the campaign sends '.mb_strtolower($campaign->purpose->getLabel()).' messages.' : null,
            $template !== null && $template->workspace_id !== $campaign->workspace_id ? 'The template belongs to another workspace.' : null,
            $segment === null || $segment->workspace_id !== $campaign->workspace_id ? 'The audience belongs to another workspace.' : null,
            $template !== null && $campaign->channel === MessageChannel::Email && blank($template->subject) ? 'An email template needs a subject.' : null,
            $this->drivers->for($campaign->channel) === null ? 'No '.$campaign->channel->getLabel().' provider is connected.' : null,
            ...($template !== null && $template->channel === $campaign->channel ? array_values($this->dlt->problems($template)) : []),
        ]));
    }

    /**
     * @throws ValidationException
     */
    public function schedule(Campaign $campaign, ?CarbonImmutable $at, User $user): void
    {
        $at ??= CarbonImmutable::now();

        if ($at->lt(now()->subMinute()) || $at->gt(now()->addYear())) {
            throw ValidationException::withMessages(['scheduled_for' => 'Choose a time from now up to a year ahead.']);
        }

        if (($problems = $this->problems($campaign)) !== []) {
            throw ValidationException::withMessages(['campaign' => $problems[0]]);
        }

        $moved = Campaign::query()->whereKey($campaign->getKey())->where('status', CampaignStatus::Draft)->update([
            'status' => CampaignStatus::Scheduled,
            'scheduled_for' => $at->utc(),
            'scheduled_by_user_id' => $user->getKey(),
            'updated_at' => now(),
        ]);

        if ($moved === 0) {
            throw ValidationException::withMessages(['campaign' => 'Only a draft can be scheduled.']);
        }

        $campaign->refresh();
        $this->audit->log('campaign.scheduled', 'Scheduled campaign "'.$campaign->name.'" for '.$at->setTimezone(TenantContext::organization()?->timezone ?? 'UTC')->format('d M Y, H:i'), $campaign, [], $user);

        if ($at->lte(now())) {
            ProcessCampaign::dispatch($campaign->getKey());
        }
    }

    /**
     * @throws ValidationException
     */
    public function cancel(Campaign $campaign, User $user): void
    {
        $moved = Campaign::query()->whereKey($campaign->getKey())->whereIn('status', [CampaignStatus::Scheduled, CampaignStatus::Sending])->update([
            'status' => CampaignStatus::Cancelled,
            'finished_at' => now(),
            'next_run_at' => null,
            'updated_at' => now(),
        ]);

        if ($moved === 0) {
            throw ValidationException::withMessages(['campaign' => 'Only a scheduled or sending campaign can be cancelled.']);
        }

        $campaign->messages()->where('status', MarketingMessageStatus::Queued)->update(['status' => MarketingMessageStatus::Skipped, 'skip_reason' => SkipReason::Cancelled, 'updated_at' => now()]);
        $this->recount($campaign->refresh());
        $this->audit->log('campaign.cancelled', 'Cancelled campaign "'.$campaign->name.'"', $campaign, [], $user);
    }

    /**
     * Send the template, with sample values, to the team member's own
     * address. Email only; limited per hour.
     *
     * @throws ValidationException
     */
    public function sendTest(MessageTemplate $template, User $user): void
    {
        if ($template->channel !== MessageChannel::Email) {
            throw ValidationException::withMessages(['template' => 'Test sends are available for email templates.']);
        }

        $key = 'marketing-test:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, (int) config('fynnhub.marketing.test_sends_per_hour'))) {
            throw ValidationException::withMessages(['template' => 'Too many test emails this hour. Try again later.']);
        }

        RateLimiter::hit($key, 3600);
        $preview = $this->renderer->preview($template);

        Mail::to($user->email)->send(new MarketingEmail(
            subjectLine: '[Test] '.$preview->subject,
            body: $preview->body,
            senderName: (string) (TenantContext::organization()?->name ?? config('mail.from.name')),
        ));
    }

    /**
     * Do the work that is due: start the campaign, fix its audience, send
     * waiting messages for up to `$budgetSeconds`. Returns when to run
     * again (also stored as `next_run_at` for the scheduler), or null when
     * there is nothing left to do.
     */
    public function process(Campaign $campaign, int $budgetSeconds = 50): ?CarbonImmutable
    {
        $this->start($campaign);
        $campaign->refresh();

        if ($campaign->status !== CampaignStatus::Sending) {
            return null;
        }

        if ($campaign->audience_built_at === null) {
            $this->buildAudience($campaign);
        }

        $template = $campaign->template;
        $deadline = microtime(true) + $budgetSeconds;
        $limit = max(1, (int) config('fynnhub.marketing.send_per_minute'));

        $due = $campaign->messages()
            ->where('status', MarketingMessageStatus::Queued)
            ->where(fn ($query) => $query->whereNull('not_before')->orWhere('not_before', '<=', now()->utc()))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($due as $message) {
            if (microtime(true) > $deadline || Campaign::query()->whereKey($campaign->getKey())->value('status') !== CampaignStatus::Sending) {
                break;
            }

            $this->sender->send($message->setRelation('campaign', $campaign), $template);
        }

        $this->recount($campaign);

        if (! $campaign->messages()->where('status', MarketingMessageStatus::Queued)->exists()) {
            $finished = Campaign::query()->whereKey($campaign->getKey())->where('status', CampaignStatus::Sending)->update(['status' => CampaignStatus::Sent, 'finished_at' => now(), 'next_run_at' => null, 'updated_at' => now()]);

            if ($finished === 1) {
                $campaign->refresh();
                $this->audit->log('campaign.sent', 'Campaign "'.$campaign->name.'" finished: '.$campaign->sent.' sent, '.$campaign->skipped.' skipped, '.$campaign->failed.' failed', $campaign);
            }

            return null;
        }

        $next = $this->nextRun($campaign);
        Campaign::query()->whereKey($campaign->getKey())->where('status', CampaignStatus::Sending)->update(['next_run_at' => $next->utc()]);

        return $next;
    }

    /**
     * In a minute while messages are due (the per-minute pace), otherwise
     * when the first waiting message becomes due (a retry, or the morning
     * after quiet hours).
     */
    private function nextRun(Campaign $campaign): CarbonImmutable
    {
        $queued = $campaign->messages()->where('status', MarketingMessageStatus::Queued);

        if ((clone $queued)->where(fn ($query) => $query->whereNull('not_before')->orWhere('not_before', '<=', now()->utc()))->exists()) {
            return CarbonImmutable::now()->addMinute();
        }

        return CarbonImmutable::parse((string) (clone $queued)->min('not_before'), 'UTC');
    }

    /**
     * Scheduled and due → sending. Only one worker wins.
     */
    private function start(Campaign $campaign): void
    {
        Campaign::query()
            ->whereKey($campaign->getKey())
            ->where('status', CampaignStatus::Scheduled)
            ->where('scheduled_for', '<=', now()->utc())
            ->update(['status' => CampaignStatus::Sending, 'started_at' => now(), 'updated_at' => now()]);
    }

    /**
     * One message per person in the audience at the moment the campaign
     * starts. Repeatable: a person already listed is not added again.
     */
    private function buildAudience(Campaign $campaign): void
    {
        $notBefore = $campaign->channel->hasQuietHours() ? $this->rules->earliestSend($campaign->channel) : null;

        foreach ($this->audiences->recipients($campaign->segment)->chunk(500) as $chunk) {
            $contacts = Contact::query()->whereKey($chunk->pluck('contact_id')->all())->get()->keyBy('id');

            DB::transaction(function () use ($campaign, $chunk, $contacts, $notBefore): void {
                foreach ($chunk as $recipient) {
                    $contact = $contacts->get($recipient['contact_id']);

                    if ($contact === null) {
                        continue;
                    }

                    $reason = $this->rules->skipReason($contact, $campaign->channel, $campaign->purpose);

                    MarketingMessage::query()->firstOrCreate(
                        ['campaign_id' => $campaign->getKey(), 'contact_id' => $contact->getKey()],
                        [
                            'workspace_id' => $campaign->workspace_id,
                            'lead_id' => $recipient['lead_id'],
                            'channel' => $campaign->channel,
                            'purpose' => $campaign->purpose,
                            'status' => $reason === null ? MarketingMessageStatus::Queued : MarketingMessageStatus::Skipped,
                            'skip_reason' => $reason,
                            'not_before' => $reason === null ? $notBefore : null,
                        ],
                    );
                }
            });
        }

        $campaign->forceFill(['audience_built_at' => now()])->save();
        $this->recount($campaign);
    }

    private function recount(Campaign $campaign): void
    {
        $counts = $campaign->messages()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $campaign->forceFill([
            'recipients' => (int) $counts->sum(),
            'sent' => (int) ($counts[MarketingMessageStatus::Sent->value] ?? 0),
            'skipped' => (int) ($counts[MarketingMessageStatus::Skipped->value] ?? 0),
            'failed' => (int) ($counts[MarketingMessageStatus::Failed->value] ?? 0),
        ])->save();
    }
}
