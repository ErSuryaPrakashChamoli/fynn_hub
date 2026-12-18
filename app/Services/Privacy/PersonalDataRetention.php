<?php

namespace App\Services\Privacy;

use App\Enums\ImportStatus;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\LeadImportRow;
use App\Models\MarketingMessage;
use App\Models\Organization;
use App\Models\OutcomeImport;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Imports\LeadImportManager;
use App\Services\Imports\OutcomeImportManager;
use App\Support\Tenancy\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * How long an organization keeps the personal data of its leads, kept in
 * `settings.retention`: a number of months (`months`) and who switched it
 * on after seeing what it would erase (`confirmed_by_user_id`,
 * `confirmed_at`). Nothing is erased until both are there, and a changed
 * period has to be confirmed again.
 *
 * A person is due once nothing has happened with them for the whole
 * period: no enquiry, no step in any lead's history, no news from the LMS,
 * no consent given or withdrawn, no reply and no link followed. They are
 * then erased exactly as when they ask for it (see PersonalDataRequests).
 * What came in but never became a lead goes by its own age.
 *
 * Everything here works on the current tenant.
 */
class PersonalDataRetention
{
    public const int MinMonths = 3;

    public const int MaxMonths = 120;

    public const string RunAction = 'retention.applied';

    public function __construct(
        private PersonalDataRequests $requests,
        private LeadImportManager $leadImports,
        private OutcomeImportManager $outcomeImports,
        private AuditLogger $audit,
    ) {}

    /**
     * The organization's period; null while it keeps personal data until
     * someone asks for its erasure.
     */
    public static function months(Organization $organization): ?int
    {
        $months = $organization->settings['retention']['months'] ?? null;

        return is_int($months) && $months >= self::MinMonths && $months <= self::MaxMonths ? $months : null;
    }

    public static function isOn(Organization $organization): bool
    {
        return self::months($organization) !== null && filled($organization->settings['retention']['confirmed_at'] ?? null);
    }

    /**
     * Choose a period, or none to keep personal data. Nothing is erased
     * until it is switched on.
     *
     * @throws ValidationException
     */
    public function setPeriod(Organization $organization, ?int $months, User $actor): void
    {
        if ($months !== null && ($months < self::MinMonths || $months > self::MaxMonths)) {
            throw ValidationException::withMessages(['months' => 'Choose between '.self::MinMonths.' and '.self::MaxMonths.' months.']);
        }

        $this->change($organization, function (Organization $locked) use ($months, $actor): ?array {
            $before = self::months($locked);

            if ($before === $months) {
                return $locked->settings['retention'] ?? null;
            }

            $this->audit->log(
                'organization.retention_changed',
                $months === null ? 'Personal data retention switched off' : "Personal data retention set to {$months} months, not switched on yet",
                $locked,
                ['from' => $before, 'to' => $months],
                $actor,
            );

            return $months === null ? null : ['months' => $months];
        });
    }

    /**
     * Let the nightly run erase what is due under the period the owner has
     * just seen the report of.
     *
     * @throws ValidationException
     */
    public function switchOn(Organization $organization, int $months, User $actor): void
    {
        $this->change($organization, function (Organization $locked) use ($months, $actor): array {
            if (self::months($locked) !== $months) {
                throw ValidationException::withMessages(['months' => 'The period was changed meanwhile. Check the new report first.']);
            }

            $report = $this->report($locked);
            $this->audit->log(
                'organization.retention_confirmed',
                "Personal data retention of {$months} months switched on",
                $locked,
                ['months' => $months, 'due' => collect($report)->except(['cutoff', 'years'])->all()],
                $actor,
            );

            return ['months' => $months, 'confirmed_by_user_id' => $actor->getKey(), 'confirmed_at' => now()->toIso8601String()];
        });
    }

    /**
     * What the period erases now, without erasing it; null without a
     * period. People are counted by the year they were first recorded.
     *
     * @return array{cutoff: CarbonImmutable, people: int, leads: int, open_leads: int, import_rows: int, uploads: int, requests: int, years: list<array{year: string, people: int, leads: int}>}|null
     */
    public function report(Organization $organization): ?array
    {
        $cutoff = $this->cutoff($organization);

        if ($cutoff === null) {
            return null;
        }

        $years = DB::query()
            ->fromSub($this->due($cutoff)->select('contacts.created_at')->withCount(['leads', 'leads as open_leads_count' => fn (Builder $leads) => $leads->whereNotNull('lms_accepted_at')->whereNull('lms_outcome')]), 'people')
            ->selectRaw('SUBSTR(created_at, 1, 4) as year, COUNT(*) as people, SUM(leads_count) as leads, SUM(open_leads_count) as open_leads')
            ->groupBy('year')
            ->orderBy('year')
            ->get();

        return [
            'cutoff' => $cutoff,
            'people' => (int) $years->sum('people'),
            'leads' => (int) $years->sum('leads'),
            'open_leads' => (int) $years->sum('open_leads'),
            'import_rows' => $this->failedImportRows($cutoff)->count(),
            'uploads' => $this->forgottenUploads($cutoff)->count(),
            'requests' => $this->requestsWithoutLead($cutoff)->count(),
            'years' => $years->map(fn (object $row): array => ['year' => (string) $row->year, 'people' => (int) $row->people, 'leads' => (int) $row->leads])->all(),
        ];
    }

    /**
     * The leads of the people who are due, to check before switching on.
     *
     * @return LazyCollection<int, Lead>
     */
    public function dueLeads(Organization $organization): LazyCollection
    {
        $cutoff = $this->cutoff($organization);

        return $cutoff === null ? LazyCollection::empty() : $this->leadsOf($cutoff)->with(['source', 'workspace'])->lazyById(500);
    }

    /**
     * Erase what is due, when the organization has switched retention on.
     * One person who cannot be erased does not stop the others: they are
     * reported and tried again in the next run.
     *
     * @return array{people: int, leads: int, import_rows: int, uploads: int, requests: int, failed: int}|null
     */
    public function apply(Organization $organization): ?array
    {
        $cutoff = $this->cutoff($organization);

        if ($cutoff === null || ! self::isOn($organization)) {
            return null;
        }

        $months = self::months($organization);
        $done = ['people' => 0, 'leads' => 0, 'import_rows' => 0, 'uploads' => 0, 'requests' => 0, 'failed' => 0];

        $this->due($cutoff)->select('id')->chunkById(200, function (Collection $contacts) use ($cutoff, $months, &$done): void {
            foreach ($contacts as $contact) {
                try {
                    $erased = $this->requests->expire($contact, "Retention period of {$months} months", fn (Contact $locked): bool => $this->due($cutoff)->whereKey($locked->getKey())->exists());
                } catch (Throwable $exception) {
                    report($exception);
                    $done['failed']++;

                    continue;
                }

                if ($erased !== null) {
                    $done['people']++;
                    $done['leads'] += count($erased['leads']);
                }
            }
        });

        $done['uploads'] = $this->forgottenUploads($cutoff)
            ->each(fn (LeadImport|OutcomeImport $import) => $import instanceof LeadImport ? $this->leadImports->discard($import) : $this->outcomeImports->discard($import))
            ->count();
        $done['import_rows'] = $this->failedImportRows($cutoff)->update(['values' => null]);
        $done['requests'] = $this->requestsWithoutLead($cutoff)->update(['body' => null, 'headers' => null, 'ip_address' => null, 'response_body' => null, 'body_pruned_at' => now()]);

        if (array_sum($done) > 0) {
            $this->audit->log(self::RunAction, "Retention period of {$months} months applied: {$done['people']} people erased", $organization, ['months' => $months, 'before' => $cutoff->toIso8601String(), ...$done]);
        }

        return $done;
    }

    public function lastRun(): ?AuditLog
    {
        return AuditLog::query()->where('action', self::RunAction)->latest('id')->first();
    }

    /**
     * The start of the organization's day, the period ago.
     */
    private function cutoff(Organization $organization): ?CarbonImmutable
    {
        $months = self::months($organization);

        return $months === null ? null : CarbonImmutable::now($organization->timezone)->startOfDay()->subMonthsNoOverflow($months)->setTimezone((string) config('app.timezone'));
    }

    /**
     * The history is found through leads of the organization, so it is not
     * limited to the organization again: without that, MySQL answers from
     * the index instead of reading every entry.
     *
     * @return Builder<Contact>
     */
    private function due(CarbonImmutable $cutoff): Builder
    {
        return Contact::query()
            ->whereNull('erased_at')
            ->where('contacts.created_at', '<', $cutoff)
            ->whereDoesntHave('leads', fn (Builder $leads) => $leads->where(fn (Builder $lead) => $lead->where('received_at', '>=', $cutoff)->orWhere('last_submission_at', '>=', $cutoff)))
            ->whereDoesntHave('leads.statusChanges', fn (Builder $changes) => $changes->withoutGlobalScope(OrganizationScope::class)->where('occurred_at', '>=', $cutoff))
            ->whereDoesntHave('leads.lmsState', fn (Builder $state) => $state->where('last_event_at', '>=', $cutoff))
            ->whereDoesntHave('consentRecords', fn (Builder $consents) => $consents->where('captured_at', '>=', $cutoff))
            ->whereNotIn('contacts.id', MarketingMessage::query()
                ->where(fn (Builder $message) => $message
                    ->where('replied_at', '>=', $cutoff)
                    ->orWhereHas('clicks', fn (Builder $clicks) => $clicks->where('clicked_at', '>=', $cutoff)))
                ->select('contact_id'));
    }

    /**
     * @return Builder<Lead>
     */
    private function leadsOf(CarbonImmutable $cutoff): Builder
    {
        return Lead::query()->whereIn('contact_id', $this->due($cutoff)->select('contacts.id'));
    }

    /**
     * Rows of a spreadsheet that could not become a lead: only those keep
     * their values, to be corrected.
     *
     * @return Builder<LeadImportRow>
     */
    private function failedImportRows(CarbonImmutable $cutoff): Builder
    {
        return LeadImportRow::query()->whereNotNull('values')->where('created_at', '<', $cutoff);
    }

    /**
     * Files that were uploaded and never imported.
     *
     * @return Collection<int, LeadImport|OutcomeImport>
     */
    private function forgottenUploads(CarbonImmutable $cutoff): Collection
    {
        return collect([LeadImport::class, OutcomeImport::class])
            ->flatMap(fn (string $import): Collection => $import::query()->where('status', ImportStatus::AwaitingMapping)->where('created_at', '<', $cutoff)->get());
    }

    /**
     * Requests that never led to a lead, such as ones that failed: the
     * daily clean-up keeps those so that they can be sent again.
     *
     * @return Builder<InboundMessage>
     */
    private function requestsWithoutLead(CarbonImmutable $cutoff): Builder
    {
        return InboundMessage::query()->whereNull('lead_id')->whereNull('body_pruned_at')->where('received_at', '<', $cutoff);
    }

    /**
     * Change `settings.retention` on the locked organization, so that two
     * owners cannot overwrite each other.
     *
     * @param  callable(Organization): ?array<string, mixed>  $retention
     */
    private function change(Organization $organization, callable $retention): void
    {
        DB::transaction(function () use ($organization, $retention): void {
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $locked->update(['settings' => [...$locked->settings ?? [], 'retention' => $retention($locked)]]);
        });
    }
}
