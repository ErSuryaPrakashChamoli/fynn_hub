<?php

namespace App\Services\Creators;

use App\Enums\CreatorCampaignStatus;
use App\Enums\CreatorCollaborationStatus;
use App\Enums\CreatorDeliverableStatus;
use App\Enums\CreatorPlatform;
use App\Models\Creator;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorDeliverable;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Finance\InvoiceCalculator;
use App\Services\Finance\Invoicing;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The rules of creator campaigns: who can join, when a collaboration is
 * signed and paid, how content moves to published, and the two sets of
 * figures kept for it. Closed (completed or cancelled) campaigns are kept
 * as they are.
 */
class CreatorCampaigns
{
    /**
     * Tracking codes: lower-case letters, digits and hyphens, so they match
     * UTM values whatever their case.
     */
    public const string CodePattern = '/^[a-z0-9]+(-[a-z0-9]+)*$/';

    public function __construct(private AuditLogger $audit) {}

    /**
     * A tracking code made from a name: lower case, hyphens between words,
     * at most 40 characters, with a number added if the code is taken.
     *
     * @param  callable(string): bool  $isTaken
     */
    public static function code(string $name, callable $isTaken): string
    {
        $base = Str::limit(Str::slug((string) preg_replace('/[^A-Za-z0-9]+/', ' ', Str::ascii($name))), 40, '');
        $base = rtrim($base, '-') ?: 'creator';
        $code = $base;

        for ($suffix = 2; $isTaken($code); $suffix++) {
            $code = Str::limit($base, 40 - strlen((string) $suffix) - 1, '').'-'.$suffix;
        }

        return $code;
    }

    /**
     * A free tracking code for a new campaign of the organisation.
     */
    public function campaignCode(string $name): string
    {
        return self::code($name, fn (string $code): bool => CreatorCampaign::query()->withoutGlobalScopes()
            ->where('organization_id', TenantContext::id())
            ->where('tracking_code', $code)
            ->exists());
    }

    public function changeCampaignStatus(CreatorCampaign $campaign, CreatorCampaignStatus $status, ?User $actor = null): CreatorCampaign
    {
        if (! $campaign->status->canMoveTo($status)) {
            throw ValidationException::withMessages(['status' => "A {$campaign->status->getLabel()} campaign cannot become {$status->getLabel()}."]);
        }

        $from = $campaign->status;
        $campaign->forceFill(['status' => $status])->save();
        $this->audit->log('creator_campaign.status_changed', "Creator campaign \"{$campaign->name}\" is now {$status->getLabel()}", $campaign, ['from' => $from->value, 'to' => $status->value], $actor);

        return $campaign;
    }

    /**
     * Add a creator to an open campaign. The tracking code defaults to the
     * creator's handle and must be free in the campaign.
     *
     * @param  array{fee?: mixed, terms?: ?string, tracking_code?: ?string, notes?: ?string}  $data
     */
    public function addCreator(CreatorCampaign $campaign, Creator $creator, array $data = [], ?User $actor = null): CreatorCollaboration
    {
        $this->assertOpen($campaign);

        if (! $creator->is_active) {
            throw ValidationException::withMessages(['creator_id' => 'This creator is switched off.']);
        }

        return DB::transaction(function () use ($campaign, $creator, $data, $actor): CreatorCollaboration {
            CreatorCampaign::query()->whereKey($campaign->getKey())->lockForUpdate()->firstOrFail();

            if ($campaign->collaborations()->where('creator_id', $creator->getKey())->exists()) {
                throw ValidationException::withMessages(['creator_id' => 'This creator is already in the campaign.']);
            }

            $taken = fn (string $code): bool => $campaign->collaborations()->where('tracking_code', $code)->exists();
            $code = filled($data['tracking_code'] ?? null)
                ? $this->validCode((string) $data['tracking_code'])
                : self::code($creator->handle, $taken);

            if ($taken($code)) {
                throw ValidationException::withMessages(['tracking_code' => 'Another creator in this campaign has this tracking code.']);
            }

            $collaboration = $campaign->collaborations()->create([
                'organization_id' => $campaign->organization_id,
                'workspace_id' => $campaign->workspace_id,
                'creator_id' => $creator->getKey(),
                'status' => CreatorCollaborationStatus::Shortlisted,
                'fee' => $this->money($data['fee'] ?? null, 'fee'),
                'terms' => filled($data['terms'] ?? null) ? trim((string) $data['terms']) : null,
                'tracking_code' => $code,
                'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                'created_by_user_id' => $actor?->getKey(),
            ]);

            $this->audit->log('creator_campaign.creator_added', "Added {$creator->name} to creator campaign \"{$campaign->name}\"", $collaboration, ['creator' => $creator->getKey()], $actor);

            return $collaboration;
        });
    }

    /**
     * Move a collaboration on. Signing needs the agreed fee and the date the
     * contract was signed (not in the future); a collaboration with
     * payments cannot be dropped.
     *
     * @param  array{fee?: mixed, signed_on?: mixed, terms?: ?string}  $contract
     */
    public function changeCollaborationStatus(CreatorCollaboration $collaboration, CreatorCollaborationStatus $status, array $contract = [], ?User $actor = null): CreatorCollaboration
    {
        $this->assertOpen($collaboration->campaign);

        if (! $collaboration->status->canMoveTo($status)) {
            throw ValidationException::withMessages(['status' => "A {$collaboration->status->getLabel()} creator cannot become {$status->getLabel()}."]);
        }

        $changes = ['status' => $status];

        if ($status === CreatorCollaborationStatus::Contracted && $collaboration->status !== CreatorCollaborationStatus::Completed) {
            $fee = $this->money($contract['fee'] ?? $collaboration->fee, 'fee');

            if ($fee === null) {
                throw ValidationException::withMessages(['fee' => 'Enter the agreed fee.']);
            }

            if (blank($contract['signed_on'] ?? null)) {
                throw ValidationException::withMessages(['signed_on' => 'Enter the date the contract was signed.']);
            }

            $signedOn = $this->date($contract['signed_on'], 'signed_on');

            if ($this->isFuture($signedOn)) {
                throw ValidationException::withMessages(['signed_on' => 'The contract cannot be signed in the future.']);
            }

            $changes += [
                'fee' => $fee,
                'signed_on' => $signedOn->toDateString(),
                ...(filled($contract['terms'] ?? null) ? ['terms' => trim((string) $contract['terms'])] : []),
            ];
        }

        if (in_array($status, [CreatorCollaborationStatus::Declined, CreatorCollaborationStatus::Cancelled], true) && Invoice::toMinor($collaboration->amount_paid) > 0) {
            throw ValidationException::withMessages(['status' => 'This creator has been paid. Keep the collaboration and note what was agreed instead.']);
        }

        $from = $collaboration->status;
        $collaboration->forceFill($changes)->save();
        $this->audit->log('creator_campaign.creator_status_changed', "{$collaboration->creator->name} is now {$status->getLabel()} in \"{$collaboration->campaign->name}\"", $collaboration, ['from' => $from->value, 'to' => $status->value, 'fee' => $collaboration->fee], $actor);

        return $collaboration;
    }

    /**
     * Record a payment to a signed creator, never above the agreed fee.
     */
    public function recordPayment(CreatorCollaboration $collaboration, mixed $amount, mixed $paidOn, ?User $actor = null): CreatorCollaboration
    {
        $minor = $this->minor($amount, 'amount');

        if ($minor === null || $minor <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount paid.']);
        }

        $date = $this->date($paidOn, 'paid_on');

        if ($this->isFuture($date)) {
            throw ValidationException::withMessages(['paid_on' => 'The payment date cannot be in the future.']);
        }

        return DB::transaction(function () use ($collaboration, $minor, $date, $actor): CreatorCollaboration {
            $locked = CreatorCollaboration::query()->whereKey($collaboration->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->status->isCommitted()) {
                throw ValidationException::withMessages(['amount' => 'Only signed creators are paid.']);
            }

            $paid = Invoice::toMinor($locked->amount_paid) + $minor;

            if ($paid > Invoice::toMinor($locked->fee)) {
                throw ValidationException::withMessages(['amount' => 'No more than '.Invoicing::decimal(Invoice::toMinor($locked->fee) - Invoice::toMinor($locked->amount_paid)).' is left to pay on the agreed fee.']);
            }

            $locked->forceFill(['amount_paid' => Invoicing::decimal($paid), 'paid_on' => $date->toDateString()])->save();
            $this->audit->log('creator_campaign.creator_paid', "Recorded a payment of {$locked->campaign->currency} ".Invoicing::decimal($minor)." to {$locked->creator->name}", $locked, ['amount' => Invoicing::decimal($minor), 'paid_on' => $date->toDateString()], $actor);

            return $locked;
        });
    }

    /**
     * Plan a piece of content for a creator who has not dropped out.
     *
     * @param  array<string, mixed>  $data
     */
    public function addDeliverable(CreatorCollaboration $collaboration, array $data, ?User $actor = null): CreatorDeliverable
    {
        $this->assertOpen($collaboration->campaign);

        if (in_array($collaboration->status, [CreatorCollaborationStatus::Declined, CreatorCollaborationStatus::Cancelled], true)) {
            throw ValidationException::withMessages(['creator_collaboration_id' => 'This creator is no longer in the campaign.']);
        }

        $platform = $data['platform'] ?? $collaboration->creator->platform;
        $platform = $platform instanceof CreatorPlatform ? $platform : CreatorPlatform::tryFrom((string) $platform);

        if ($platform === null || ! in_array($platform, $collaboration->creator->platforms(), true)) {
            throw ValidationException::withMessages(['platform' => "{$collaboration->creator->name} has no profile on ".($platform?->getLabel() ?? 'that platform').'. Add the profile to the creator first.']);
        }

        $deliverable = $collaboration->deliverables()->create([
            'organization_id' => $collaboration->organization_id,
            'workspace_id' => $collaboration->workspace_id,
            'platform' => $platform,
            'format' => $data['format'],
            'title' => trim((string) $data['title']),
            'due_on' => $data['due_on'] ?? null,
            'status' => CreatorDeliverableStatus::Planned,
        ]);

        $this->audit->log('creator_campaign.content_planned', "Planned \"{$deliverable->title}\" from {$collaboration->creator->name}", $deliverable, [], $actor);

        return $deliverable;
    }

    /**
     * Move content on by hand: back to planned, or missed. A draft is
     * submitted and approved through `CreatorContentReviews`, so approval
     * always rests on a reviewed, scanned file.
     */
    public function changeDeliverableStatus(CreatorDeliverable $deliverable, CreatorDeliverableStatus $status, ?User $actor = null): CreatorDeliverable
    {
        $this->assertOpen($deliverable->collaboration->campaign);

        if (in_array($status, [CreatorDeliverableStatus::Submitted, CreatorDeliverableStatus::Approved], true)) {
            throw ValidationException::withMessages(['status' => $status === CreatorDeliverableStatus::Approved
                ? 'Approve content by reviewing the draft the creator sent.'
                : 'Content is submitted by uploading the creator\'s draft.']);
        }

        if (! $deliverable->status->canMoveTo($status)) {
            throw ValidationException::withMessages(['status' => "{$deliverable->status->getLabel()} content cannot become {$status->getLabel()}."]);
        }

        $from = $deliverable->status;
        $deliverable->forceFill(['status' => $status])->save();
        $this->audit->log('creator_campaign.content_status_changed', "\"{$deliverable->title}\" is now {$status->getLabel()}", $deliverable, ['from' => $from->value, 'to' => $status->value], $actor);

        return $deliverable;
    }

    /**
     * Record that the content went live, with its public link, from a signed
     * creator. Approval comes first unless the content was already late.
     */
    public function publish(CreatorDeliverable $deliverable, string $url, mixed $publishedOn, ?User $actor = null): CreatorDeliverable
    {
        $this->assertOpen($deliverable->collaboration->campaign);

        if (! $deliverable->collaboration->status->isCommitted()) {
            throw ValidationException::withMessages(['published_url' => 'Sign the creator before recording what they published.']);
        }

        if (! in_array($deliverable->status, [CreatorDeliverableStatus::Approved, CreatorDeliverableStatus::Missed], true)) {
            throw ValidationException::withMessages(['published_url' => 'Approve the content before it is published.']);
        }

        if (! preg_match('#^https?://[^\s/$.?\#].[^\s]*$#i', trim($url)) || mb_strlen(trim($url)) > 500) {
            throw ValidationException::withMessages(['published_url' => 'Enter the public link to the content.']);
        }

        $date = $this->date($publishedOn, 'published_on');

        if ($this->isFuture($date)) {
            throw ValidationException::withMessages(['published_on' => 'The publishing date cannot be in the future.']);
        }

        $deliverable->forceFill([
            'status' => CreatorDeliverableStatus::Published,
            'published_url' => trim($url),
            'published_on' => $date->toDateString(),
        ])->save();
        $this->audit->log('creator_campaign.content_published', "\"{$deliverable->title}\" was published", $deliverable, ['url' => $deliverable->published_url], $actor);

        return $deliverable;
    }

    /**
     * Keep the figures for published content, as the creator reported them
     * or, with how they were checked, as verified on the platform.
     *
     * @param  array<string, mixed>  $metrics  views, reach, engagements, clicks
     */
    public function recordMetrics(CreatorDeliverable $deliverable, array $metrics, bool $verified, ?string $note = null, ?User $actor = null): CreatorDeliverable
    {
        if ($deliverable->status !== CreatorDeliverableStatus::Published) {
            throw ValidationException::withMessages(['metrics' => 'Figures are kept for published content only.']);
        }

        if ($verified && blank($note)) {
            throw ValidationException::withMessages(['verification_note' => 'Say how the figures were checked, for example "Instagram insights shared on screen".']);
        }

        $prefix = $verified ? 'verified_' : 'reported_';
        $values = [];

        foreach (CreatorDeliverable::Metrics as $metric) {
            $value = $metrics[$metric] ?? null;

            if (blank($value)) {
                $values[$prefix.$metric] = null;

                continue;
            }

            if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
                throw ValidationException::withMessages([$metric => 'Enter each figure as a whole number, zero or more.']);
            }

            $values[$prefix.$metric] = (int) $value;
        }

        if (array_filter($values, fn (?int $value): bool => $value !== null) === []) {
            throw ValidationException::withMessages(['metrics' => 'Enter at least one figure.']);
        }

        $deliverable->forceFill([
            ...$values,
            ...($verified
                ? ['verified_at' => now(), 'verified_by_user_id' => $actor?->getKey(), 'verification_note' => mb_substr(trim((string) $note), 0, 500)]
                : ['reported_at' => now()]),
        ])->save();
        $this->audit->log($verified ? 'creator_campaign.figures_verified' : 'creator_campaign.figures_reported', ($verified ? 'Verified' : 'Recorded reported').' figures for "'.$deliverable->title.'"', $deliverable, $values, $actor);

        return $deliverable;
    }

    private function assertOpen(CreatorCampaign $campaign): void
    {
        if (! $campaign->status->isOpen()) {
            throw ValidationException::withMessages(['campaign' => "This campaign is {$campaign->status->getLabel()}. Reopen it to make changes."]);
        }
    }

    /**
     * A calendar date as entered.
     */
    private function date(mixed $value, string $field): CarbonImmutable
    {
        try {
            return CarbonImmutable::parse(is_string($value) ? $value : (string) ($value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value))->startOfDay();
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages([$field => 'Enter a valid date.']);
        }
    }

    /**
     * Whether a calendar date is after today in the organisation's calendar.
     */
    private function isFuture(CarbonImmutable $date): bool
    {
        return $date->toDateString() > CarbonImmutable::today(TenantContext::timezone())->toDateString();
    }

    private function validCode(string $code): string
    {
        $code = mb_strtolower(trim($code));

        if (! preg_match(self::CodePattern, $code) || strlen($code) > 50) {
            throw ValidationException::withMessages(['tracking_code' => 'Use lower-case letters, digits and single hyphens, at most 50 characters.']);
        }

        return $code;
    }

    /**
     * An amount as a decimal string, null when blank.
     */
    private function money(mixed $amount, string $field): ?string
    {
        $minor = $this->minor($amount, $field);

        return $minor === null ? null : Invoicing::decimal($minor);
    }

    private function minor(mixed $amount, string $field): ?int
    {
        if (blank($amount)) {
            return null;
        }

        try {
            $minor = InvoiceCalculator::hundredths($amount);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'Enter the amount as a number.']);
        }

        if ($minor < 0) {
            throw ValidationException::withMessages([$field => 'Amounts cannot be below zero.']);
        }

        return $minor;
    }
}
