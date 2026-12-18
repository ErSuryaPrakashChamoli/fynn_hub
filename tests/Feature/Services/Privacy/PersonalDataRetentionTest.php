<?php

use App\Enums\ImportRowStatus;
use App\Enums\ImportStatus;
use App\Enums\InboundStatus;
use App\Enums\LmsOutcome;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessagePurpose;
use App\Enums\OrganizationStatus;
use App\Enums\StatusHistoryKind;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\LeadImportRow;
use App\Models\MarketingMessage;
use App\Models\Organization;
use App\Models\OutcomeImport;
use App\Models\User;
use App\Services\Privacy\PersonalDataRetention;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

/**
 * Twelve months before the start of 18 December 2026 in India.
 */
const RetentionCutoff = '2025-12-17 18:30:00';

const JustBeforeRetentionCutoff = '2025-12-17 18:29:59';

beforeEach(function () {
    $this->travelTo('2026-12-18 10:00:00');
    $this->organization->update(['timezone' => 'Asia/Kolkata']);
    $this->retention = app(PersonalDataRetention::class);
    $this->owner = User::factory()->role(UserRole::Owner)->create();
});

/**
 * A lead of a person nothing has happened with since they enquired.
 *
 * @param  array<string, mixed>  $attributes
 */
function quietLead(array $attributes = [], string $since = '2024-05-01 09:00:00'): Lead
{
    $contact = Contact::factory()->create(['name' => 'Riya Sen', 'created_at' => $since]);

    return Lead::factory()->create(['contact_id' => $contact->id, 'customer_name' => 'Riya Sen', 'received_at' => $since, 'last_submission_at' => $since, ...$attributes]);
}

function keepPersonalDataFor(int $months, ?Organization $organization = null): Organization
{
    $organization ??= test()->organization;
    test()->retention->setPeriod($organization, $months, test()->owner);
    test()->retention->switchOn($organization, $months, test()->owner);

    return $organization->refresh();
}

it('erases people nothing has happened with for the whole period, and says so in the audit log', function () {
    $quiet = quietLead(['lms_record_id' => 'LMS-77']);
    $second = Lead::factory()->create(['contact_id' => $quiet->contact_id, 'received_at' => '2024-07-01 09:00:00', 'last_submission_at' => null]);
    $askedLongAgo = quietLead()->contact;
    $askedLongAgo->update(['erased_at' => '2024-06-01 09:00:00']);
    $recent = quietLead(since: '2026-03-01 09:00:00');
    $foreign = TenantContext::run(Organization::factory()->create(), fn () => quietLead());

    expect($this->retention->apply(keepPersonalDataFor(12)))->toBe(['people' => 1, 'leads' => 2, 'import_rows' => 0, 'uploads' => 0, 'requests' => 0, 'failed' => 0])
        ->and($askedLongAgo->fresh()->erased_at->toDateTimeString())->toBe('2024-06-01 09:00:00')
        ->and($quiet->contact->fresh())->name->toBeNull()->mobile->toBeNull()->erased_at->not->toBeNull()
        ->and($quiet->fresh())->customer_name->toBeNull()->reference->toBe($quiet->reference)
        ->and($quiet->statusChanges()->sole())->label->toBe('Personal data erased')->description->toBe('Retention period of 12 months')->user_id->toBeNull()
        ->and($recent->fresh()->customer_name)->toBe('Riya Sen')
        ->and(Lead::query()->withoutGlobalScopes()->find($foreign->id)->customer_name)->toBe('Riya Sen')
        ->and(AuditLog::query()->where('action', 'contact.erased')->sole())
        ->actor_type->toBe('system')
        ->properties->toMatchArray(['leads' => [$quiet->reference, $second->reference], 'lms_records' => ['LMS-77'], 'reason' => 'Retention period of 12 months'])
        ->and($this->retention->lastRun()->properties)->toMatchArray(['months' => 12, 'before' => '2025-12-17T18:30:00+00:00', 'people' => 1, 'leads' => 2]);

    expect($this->retention->apply($this->organization->fresh()))->people->toBe(0)
        ->and(AuditLog::query()->where('action', 'retention.applied')->count())->toBe(1);
});

it('keeps a person while anything happened with them in the period', function (Closure $happens) {
    $lead = quietLead();
    keepPersonalDataFor(12);

    $happens($lead, RetentionCutoff);
    expect($this->retention->report($this->organization)['people'])->toBe(0)
        ->and($this->retention->apply($this->organization)['people'])->toBe(0);

    $happens($lead, JustBeforeRetentionCutoff);
    expect($this->retention->report($this->organization)['people'])->toBe(1)
        ->and($this->retention->apply($this->organization)['people'])->toBe(1);
})->with([
    'they were first recorded' => [fn (Lead $lead, string $at) => $lead->contact->forceFill(['created_at' => $at])->save()],
    'they enquired' => [fn (Lead $lead, string $at) => $lead->forceFill(['received_at' => $at])->save()],
    'they sent a form again' => [fn (Lead $lead, string $at) => $lead->forceFill(['last_submission_at' => $at])->save()],
    'another of their leads is recent' => [fn (Lead $lead, string $at) => Lead::query()->updateOrCreate(['contact_id' => $lead->contact_id, 'customer_name' => 'Second'], Lead::factory()->raw(['contact_id' => $lead->contact_id, 'customer_name' => 'Second', 'reference' => 'FH-25-900001', 'received_at' => $at, 'last_submission_at' => null]))],
    'a step in the history' => [function (Lead $lead, string $at): void {
        $lead->statusChanges()->delete();
        $lead->statusChanges()->create(['kind' => StatusHistoryKind::Intake, 'label' => 'Documents received', 'occurred_at' => $at]);
    }],
    'news from the LMS' => [fn (Lead $lead, string $at) => $lead->lmsState()->updateOrCreate([], ['last_event_at' => $at])],
    'a consent' => [function (Lead $lead, string $at): void {
        ConsentRecord::query()->delete();
        ConsentRecord::factory()->create(['contact_id' => $lead->contact_id, 'lead_id' => null, 'captured_at' => $at]);
    }],
    'a reply to a message' => [fn (Lead $lead, string $at) => messageTo($lead)->forceFill(['replied_at' => $at])->save()],
    'a link followed' => [function (Lead $lead, string $at): void {
        $message = messageTo($lead);
        $message->clicks()->delete();
        $message->clicks()->create(['workspace_id' => $lead->workspace_id, 'url' => 'https://fynnedge.example/offer', 'clicked_at' => $at]);
    }],
]);

function messageTo(Lead $lead): MarketingMessage
{
    return MarketingMessage::query()->firstOrCreate(['contact_id' => $lead->contact_id], [
        'workspace_id' => $lead->workspace_id, 'lead_id' => $lead->id, 'channel' => 'whatsapp',
        'purpose' => MessagePurpose::Marketing, 'status' => MarketingMessageStatus::Sent, 'recipient' => '9876543210', 'sent_at' => '2024-06-01 09:00:00',
    ]);
}

it('erases nothing until an owner has switched on the period it has now', function (Closure $arrange) {
    $lead = quietLead();
    $arrange($this->retention, $this->organization, $this->owner);

    expect($this->retention->apply($this->organization->fresh()))->toBeNull()
        ->and($lead->fresh()->customer_name)->toBe('Riya Sen');
})->with([
    'no period' => [fn () => null],
    'a period only' => [fn (PersonalDataRetention $retention, Organization $organization, User $owner) => $retention->setPeriod($organization, 12, $owner)],
    'a period changed since' => [function (PersonalDataRetention $retention, Organization $organization, User $owner): void {
        keepPersonalDataFor(24);
        $retention->setPeriod($organization, 12, $owner);
    }],
    'switched off since' => [function (PersonalDataRetention $retention, Organization $organization, User $owner): void {
        keepPersonalDataFor(12);
        $retention->setPeriod($organization, null, $owner);
    }],
    'a period that was never allowed' => [fn (PersonalDataRetention $retention, Organization $organization) => $organization->update(['settings' => ['retention' => ['months' => 1, 'confirmed_at' => '2026-12-01T00:00:00+00:00']]])],
]);

it('records each change of the period and who switched it on, after what they saw', function () {
    quietLead();
    $this->organization->update(['settings' => ['alert_email' => 'ops@example.com']]);
    keepPersonalDataFor(12);

    expect($this->organization->settings)->toBe([
        'alert_email' => 'ops@example.com',
        'retention' => ['months' => 12, 'confirmed_by_user_id' => $this->owner->id, 'confirmed_at' => '2026-12-18T10:00:00+00:00'],
    ]);

    $this->retention->setPeriod($this->organization, 12, $this->owner);
    expect(PersonalDataRetention::isOn($this->organization->refresh()))->toBeTrue();

    $this->retention->setPeriod($this->organization, 24, $this->owner);
    $this->retention->setPeriod($this->organization, null, $this->owner);

    expect(PersonalDataRetention::months($this->organization->refresh()))->toBeNull()
        ->and(AuditLog::query()->where('action', 'organization.retention_changed')->orderBy('id')->get()->map(fn (AuditLog $entry): array => [$entry->user_id, $entry->properties])->all())->toBe([
            [$this->owner->id, ['from' => null, 'to' => 12]],
            [$this->owner->id, ['from' => 12, 'to' => 24]],
            [$this->owner->id, ['from' => 24, 'to' => null]],
        ])
        ->and(AuditLog::query()->where('action', 'organization.retention_confirmed')->sole())
        ->user_id->toBe($this->owner->id)
        ->properties->toBe(['months' => 12, 'due' => ['people' => 1, 'leads' => 1, 'open_leads' => 0, 'import_rows' => 0, 'uploads' => 0, 'requests' => 0]]);
});

it('accepts a period of 3 to 120 months', function (int $months, bool $accepted) {
    $set = fn () => $this->retention->setPeriod($this->organization, $months, $this->owner);

    $accepted ? $set() : expect($set)->toThrow(ValidationException::class, 'Choose between 3 and 120 months.');

    expect(PersonalDataRetention::months($this->organization->fresh()))->toBe($accepted ? $months : null);
})->with([[2, false], [3, true], [120, true], [121, false]]);

it('does not switch on another period than the owner saw', function () {
    $this->retention->setPeriod($this->organization, 12, $this->owner);

    expect(fn () => $this->retention->switchOn($this->organization, 24, $this->owner))->toThrow(ValidationException::class, 'The period was changed meanwhile')
        ->and(PersonalDataRetention::isOn($this->organization->fresh()))->toBeFalse();
});

it('reports what is due by year without changing anything', function () {
    $open = quietLead(['lms_accepted_at' => '2024-05-01 09:00:00']);
    Lead::factory()->create(['contact_id' => $open->contact_id, 'received_at' => '2025-01-01 00:00:00', 'last_submission_at' => null, 'lms_accepted_at' => '2025-01-01 00:00:00', 'lms_outcome' => LmsOutcome::NotApproved]);
    quietLead(since: '2025-02-01 09:00:00');
    quietLead(since: '2026-02-01 09:00:00');
    $this->retention->setPeriod($this->organization, 12, $this->owner);

    $report = $this->retention->report($this->organization->refresh());

    expect($report['cutoff']->toDateTimeString())->toBe(RetentionCutoff)
        ->and(collect($report)->except('cutoff')->all())->toBe([
            'people' => 2, 'leads' => 3, 'open_leads' => 1, 'import_rows' => 0, 'uploads' => 0, 'requests' => 0,
            'years' => [['year' => '2024', 'people' => 1, 'leads' => 2], ['year' => '2025', 'people' => 1, 'leads' => 1]],
        ])
        ->and($this->retention->dueLeads($this->organization)->count())->toBe(3)
        ->and(Contact::query()->whereNotNull('erased_at')->exists())->toBeFalse();
});

it('counts back to the last day of a shorter month', function () {
    $this->travelTo('2026-05-31 10:00:00');
    $this->retention->setPeriod($this->organization, 3, $this->owner);

    expect($this->retention->report($this->organization->refresh())['cutoff']->setTimezone('Asia/Kolkata')->toDateTimeString())->toBe('2026-02-28 00:00:00');
});

it('clears what came in before the period and never became a lead', function () {
    $disk = Storage::fake(config('fynnhub.imports.disk'));
    $row = fn (string $at): LeadImportRow => tap(LeadImportRow::query()->create(['lead_import_id' => LeadImport::factory()->create(['status' => ImportStatus::Completed])->id, 'row_number' => 2, 'status' => ImportRowStatus::Failed, 'errors' => ['No mobile'], 'values' => ['name' => 'Riya Sen']]), fn (LeadImportRow $row) => $row->forceFill(['created_at' => $at])->save());
    $upload = function (string $import, string $at, ImportStatus $status = ImportStatus::AwaitingMapping) use ($disk) {
        $disk->put($path = 'lead-imports/'.fake()->uuid().'.csv', 'Riya Sen,9876543210');

        return $import::factory()->create(['status' => $status, 'file_path' => $path, 'created_at' => $at]);
    };
    $request = fn (string $at): InboundMessage => InboundMessage::factory()->create(['status' => InboundStatus::Failed, 'received_at' => $at, 'body' => '{"name":"Riya Sen"}', 'headers' => ['user-agent' => ['Chrome']], 'ip_address' => '203.0.113.9', 'response_body' => ['error' => 'Riya Sen']]);

    $old = [$row(JustBeforeRetentionCutoff), $upload(LeadImport::class, JustBeforeRetentionCutoff), $upload(OutcomeImport::class, JustBeforeRetentionCutoff), $request(JustBeforeRetentionCutoff)];
    $kept = [$row(RetentionCutoff), $upload(LeadImport::class, RetentionCutoff), $upload(OutcomeImport::class, RetentionCutoff), $request(RetentionCutoff)];
    $running = $upload(LeadImport::class, JustBeforeRetentionCutoff, ImportStatus::Processing);
    $ofLead = InboundMessage::factory()->create(['lead_id' => quietLead(since: '2026-03-01 09:00:00')->id, 'received_at' => JustBeforeRetentionCutoff, 'body' => '{}']);
    keepPersonalDataFor(12);

    $counts = ['import_rows' => 1, 'uploads' => 2, 'requests' => 1];
    expect($this->retention->report($this->organization))->toMatchArray($counts)
        ->and($this->retention->apply($this->organization))->toMatchArray($counts)
        ->and($old[0]->fresh())->values->toBeNull()->errors->toBe(['No mobile'])
        ->and($old[1]->fresh())->toBeNull()
        ->and($old[2]->fresh())->toBeNull()
        ->and($old[3]->fresh())->body->toBeNull()->headers->toBeNull()->ip_address->toBeNull()->response_body->toBeNull()->body_pruned_at->not->toBeNull()
        ->and($disk->exists($old[1]->file_path) || $disk->exists($old[2]->file_path))->toBeFalse()
        ->and($kept[0]->fresh()->values)->toBe(['name' => 'Riya Sen'])
        ->and($disk->exists($kept[1]->file_path) && $disk->exists($kept[2]->file_path) && $disk->exists($running->file_path))->toBeTrue()
        ->and($kept[3]->fresh()->body)->toBe('{"name":"Riya Sen"}')
        ->and($ofLead->fresh()->body)->toBe('{}');

    expect($this->retention->report($this->organization))->toMatchArray(['import_rows' => 0, 'uploads' => 0, 'requests' => 0]);
});

it('leaves a person alone who comes back while the run is going on', function () {
    $first = quietLead();
    $returning = quietLead();
    $last = quietLead();
    keepPersonalDataFor(12);
    Contact::saved(fn (Contact $contact) => $contact->is($first->contact) ? Lead::factory()->create(['contact_id' => $returning->contact_id, 'received_at' => now()]) : null);

    expect($this->retention->apply($this->organization)['people'])->toBe(2)
        ->and($first->fresh()->customer_name)->toBeNull()
        ->and($returning->fresh()->customer_name)->toBe('Riya Sen')
        ->and($last->fresh()->customer_name)->toBeNull();
});

it('goes on after a person it cannot erase, leaves them whole and reports it', function () {
    Exceptions::fake();
    $stuck = quietLead();
    $next = quietLead();
    keepPersonalDataFor(12);
    Contact::saved(fn (Contact $contact) => $contact->is($stuck->contact) ? throw new RuntimeException('Lost connection') : null);

    $this->artisan('fynnhub:retention')->expectsOutputToContain('1 person(s) with 1 lead(s)')->expectsOutputToContain('1 failed')->assertFailed();

    Exceptions::assertReported(RuntimeException::class);
    expect($next->fresh()->customer_name)->toBeNull()
        ->and($stuck->contact->fresh())->name->toBe('Riya Sen')->erased_at->toBeNull()
        ->and($this->retention->lastRun()->properties)->toMatchArray(['people' => 1, 'failed' => 1]);
});

it('runs for every organization that switched it on, suspended ones too, whatever happens in another', function () {
    Exceptions::fake();
    Storage::fake(config('fynnhub.imports.disk'));
    LeadImport::factory()->create(['status' => ImportStatus::AwaitingMapping, 'file_path' => null, 'created_at' => '2024-05-01 09:00:00']);
    LeadImport::deleting(fn () => throw new RuntimeException('Disk gone'));
    keepPersonalDataFor(12);
    $suspended = Organization::factory()->create(['name' => 'Asha Loans', 'status' => OrganizationStatus::Suspended]);
    $lead = TenantContext::run($suspended, function () use ($suspended): Lead {
        $lead = quietLead();
        keepPersonalDataFor(12, $suspended);

        return $lead;
    });

    $this->artisan('fynnhub:retention')
        ->expectsOutputToContain("{$this->organization->name}: Disk gone")
        ->expectsOutputToContain('Asha Loans: 1 person(s) with 1 lead(s), 0 failed import row(s), 0 unused upload(s) and 0 request(s) erased, 0 failed.')
        ->assertFailed();

    Exceptions::assertReported(RuntimeException::class);
    expect(Lead::query()->withoutGlobalScopes()->find($lead->id)->customer_name)->toBeNull();
});

it('shows what is due on a dry run, also before it is switched on, and changes nothing', function () {
    $lead = quietLead();
    $this->artisan('fynnhub:retention --dry-run')->doesntExpectOutputToContain('due')->assertSuccessful();
    $this->retention->setPeriod($this->organization, 12, $this->owner);

    $this->artisan('fynnhub:retention --dry-run')
        ->expectsOutputToContain("{$this->organization->name} (not switched on): 1 person(s) with 1 lead(s)")
        ->assertSuccessful();
    $this->retention->switchOn($this->organization, 12, $this->owner);
    $this->artisan('fynnhub:retention --dry-run')->expectsOutputToContain('(switched on)')->assertSuccessful();

    expect($lead->fresh()->customer_name)->toBe('Riya Sen');

    $this->artisan('fynnhub:retention')->expectsOutputToContain('erased, 0 failed')->assertSuccessful();

    expect($lead->fresh()->customer_name)->toBeNull();
});
