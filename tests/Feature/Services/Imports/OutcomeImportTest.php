<?php

use App\Enums\ImportStatus;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\StatusHistoryKind;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Jobs\ProcessOutcomeImport;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LeadStatusChange;
use App\Models\Membership;
use App\Models\OutcomeImport;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Imports\OutcomeFields;
use App\Services\Imports\OutcomeImportManager;
use App\Services\Leads\SalesOutcomeRecorder;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'UTC'));
    Storage::fake('local');
    $this->user = User::factory()->role(UserRole::Operations)->create(['name' => 'Priya Nair']);
    $this->manager = app(OutcomeImportManager::class);
});

/**
 * Store a sales outcome file as the panel's upload field would and
 * register it.
 *
 * @param  list<list<string>>  $rows  the first row holds the headers
 */
function outcomeFile(array $rows, string $name = 'outcomes.csv', ?User $user = null): OutcomeImport
{
    $path = 'outcome-imports/'.TenantContext::id().'/'.uniqid().'.csv';
    $handle = fopen('php://temp', 'r+');

    foreach ($rows as $row) {
        fputcsv($handle, $row, escape: '');
    }

    rewind($handle);
    Storage::disk('local')->put($path, stream_get_contents($handle));

    return test()->manager->prepare($path, $name, $user ?? test()->user);
}

/**
 * Import a file with the guessed mapping; the queue runs it at once.
 *
 * @param  list<list<string>>  $rows
 * @param  array<string, ?string>  $mapping
 */
function importOutcomes(array $rows, array $mapping = [], string $name = 'outcomes.csv', ?User $user = null): OutcomeImport
{
    $import = outcomeFile($rows, $name, $user);
    test()->manager->start($import, [...(array) $import->column_map, ...$mapping], $user ?? test()->user);

    return $import->fresh();
}

/**
 * A lead received on 1 December 2026 at 10:00 in the organization's time
 * zone, from a customer with this mobile number or email when given.
 *
 * @param  array<string, mixed>  $attributes
 */
function leadForOutcome(?string $mobile = null, ?string $email = null, array $attributes = []): Lead
{
    $contact = Contact::factory();
    $contact = $mobile === null ? $contact : $contact->withMobile($mobile);
    $contact = $email === null ? $contact : $contact->withEmail($email);

    return Lead::factory()->for($contact->create())->create(['received_at' => CarbonImmutable::parse('2026-12-01 10:00', TenantContext::timezone())->utc(), ...$attributes]);
}

it('recognises the columns of a typical sales sheet', function () {
    expect(OutcomeFields::guess(['Lead Reference', 'Customer Mobile', 'Mobile No.', 'Phone', 'Status', 'Lost reason', 'Sanctioned Amount', 'Date', 'Remarks']))
        ->toBe(['reference' => 'Lead Reference', 'mobile' => 'Mobile No.', 'milestone' => 'Status', 'outcome' => 'Lost reason', 'amount' => 'Sanctioned Amount', 'date' => 'Date', 'note' => 'Remarks']);
});

it('records each row\'s step and outcome on its lead as Record progress does, as the member who uploaded it', function () {
    $byReference = leadForOutcome();
    $byMobile = leadForOutcome(mobile: '9876543210');
    $byEmail = leadForOutcome(email: 'asha@example.com');

    $import = importOutcomes([
        ['Reference', 'Mobile', 'Email', 'Status', 'Outcome', 'Amount', 'Date', 'Remarks'],
        [strtolower($byReference->reference), '', '', 'Approved', '', '₹2,50,000', '05/12/2026', 'Sanction letter sent'],
        ['', '+91 98765 43210', '', '', 'not interested', '', '', ''],
        ['', '', 'Asha@Example.com', 'in_process', 'On hold', '1,000', '', ''],
    ]);

    expect($import)
        ->status->toBe(ImportStatus::Completed)
        ->total_rows->toBe(3)
        ->recorded_rows->toBe(3)
        ->unchanged_rows->toBe(0)
        ->failed_rows->toBe(0)
        ->errors->toBeNull()
        ->file_path->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and([$byReference->refresh()->lms_milestone, $byReference->lms_outcome])->toBe([LmsMilestone::Approved, null])
        ->and([$byMobile->refresh()->lms_milestone, $byMobile->lms_outcome])->toBe([null, LmsOutcome::NotInterested])
        ->and([$byEmail->refresh()->lms_milestone, $byEmail->lms_outcome])->toBe([LmsMilestone::InProcess, LmsOutcome::OnHold])
        ->and(LeadLmsState::query()->sole())
        ->lead_id->toBe($byReference->id)
        ->approved_amount->toEqual(250_000)
        ->approved_at->toIso8601String()->toBe('2026-12-04T18:30:00+00:00')
        ->and($byReference->statusChanges()->where('kind', StatusHistoryKind::Lms)->sole())
        ->description->toBe('Recorded by Priya Nair: Imported from "outcomes.csv", row 2: Sanction letter sent')
        ->user_id->toBe($this->user->id)
        ->and(AuditLog::query()->where('action', 'lead.outcome_recorded')->count())->toBe(3)
        ->and(AuditLog::query()->where('action', 'outcome_import.completed')->sole()->description)
        ->toBe('Sales outcome file "outcomes.csv" imported: 3 recorded, 0 unchanged, 0 not recorded');
});

it('records a date on the day the lead arrived from the moment it arrived', function () {
    $lead = leadForOutcome();

    importOutcomes([['Reference', 'Status', 'Date', 'Note'], [$lead->reference, 'Contacted', '2026-12-01', str_repeat('Called twice. ', 100)]]);

    $change = $lead->statusChanges()->where('kind', StatusHistoryKind::Lms)->sole();

    expect($change->occurred_at->toIso8601String())->toBe('2026-12-01T04:30:00+00:00')
        ->and($change->description)->toStartWith('Recorded by Priya Nair: Imported from "outcomes.csv", row 2: Called twice.');
});

it('leaves steps already reached and outcomes already recorded as they are, so importing again doubles nothing', function () {
    $lead = leadForOutcome();
    $ahead = leadForOutcome(attributes: ['lms_milestone' => LmsMilestone::Disbursed]);
    $rows = [['Reference', 'Status', 'Outcome'], [$lead->reference, 'Qualified', 'Carry forward'], [$ahead->reference, 'Approved', '']];

    importOutcomes($rows);
    $changes = LeadStatusChange::query()->count();
    $again = importOutcomes([...$rows, ['FH-00-000000', 'Contacted', '']], name: 'outcomes again.csv');

    expect($again)->toMatchArray(['recorded_rows' => 0, 'unchanged_rows' => 2, 'failed_rows' => 1])
        ->and(LeadStatusChange::query()->count())->toBe($changes)
        ->and($ahead->refresh()->lms_milestone)->toBe(LmsMilestone::Disbursed)
        ->and(AuditLog::query()->where('action', 'outcome_import.completed')->latest('id')->first()->description)
        ->toBe('Sales outcome file "outcomes again.csv" imported: 0 recorded, 2 unchanged, 1 not recorded')
        ->and(fn () => outcomeFile($rows))->toThrow(ValidationException::class, 'This file was already uploaded on 15 Dec 2026');
});

it('takes a file again after its import failed, and refuses other formats', function () {
    $rows = [['Reference', 'Status'], ['FH-26-000001', 'Contacted']];
    $failed = outcomeFile($rows);
    $this->manager->fail($failed, 'Worker lost');

    expect(outcomeFile($rows)->status)->toBe(ImportStatus::AwaitingMapping)
        ->and(fn () => outcomeFile($rows, 'outcomes.pdf'))->toThrow(ValidationException::class, 'Upload a CSV or Excel (.xlsx) file.');
});

it('refuses to start an import twice and does not run a finished one again', function () {
    $import = importOutcomes([['Reference', 'Status'], ['FH-00-000000', 'Contacted']]);

    $this->manager->process($import);

    expect(fn () => $this->manager->start($import, (array) $import->column_map, $this->user))->toThrow(ValidationException::class, 'This import has already been started.')
        ->and($import->refresh())->status->toBe(ImportStatus::Completed)->error->toBeNull()
        ->and(AuditLog::query()->where('action', 'outcome_import.completed')->count())->toBe(1);
});

it('goes on after a row fails unexpectedly', function () {
    $leads = [leadForOutcome(), leadForOutcome()];
    $this->mock(SalesOutcomeRecorder::class, function (MockInterface $mock) use ($leads): void {
        $mock->shouldReceive('canRecord')->andReturn(true);
        $mock->shouldReceive('record')->once()->withArgs(fn (Lead $lead): bool => $lead->is($leads[0]))->andThrow(new RuntimeException('Deadlock'));
        $mock->shouldReceive('record')->once()->withArgs(fn (Lead $lead): bool => $lead->is($leads[1]));
    });
    $this->manager = app(OutcomeImportManager::class);

    $import = importOutcomes([['Reference', 'Status'], [$leads[0]->reference, 'Contacted'], [$leads[1]->reference, 'Contacted']]);

    expect($import)->toMatchArray(['recorded_rows' => 1, 'failed_rows' => 1])
        ->and($import->errors)->toBe([['row' => 2, 'message' => 'This row could not be recorded because of an unexpected error. Try it again later.']]);
});

it('fails an import whose file is gone', function () {
    $import = outcomeFile([['Reference', 'Status'], ['FH-26-000001', 'Contacted']]);
    $import->forceFill(['status' => ImportStatus::Queued])->save();
    Storage::disk('local')->delete($import->file_path);

    $this->manager->process($import->fresh());

    expect($import->refresh())->status->toBe(ImportStatus::Failed)->error->toBe('The uploaded file is no longer available. Upload it again.');
});

it('lists each row it cannot record with the reason', function () {
    $first = leadForOutcome(mobile: '9123456780', attributes: ['received_at' => now()->subDays(4)]);
    $shared = [$first, ...array_map(fn (int $days): Lead => Lead::factory()->for($first->contact)->create(['received_at' => now()->subDays($days)]), [3, 2, 1])];
    $lead = leadForOutcome(mobile: '9000000001');
    $inLms = leadForOutcome(attributes: ['lms_record_id' => 'AI-77']);
    $erased = leadForOutcome();
    $erased->contact->forceFill(['erased_at' => now()])->save();

    $import = importOutcomes([
        ['Reference', 'Mobile', 'Status', 'Outcome', 'Amount', 'Date'],
        ['FH-00-000000', '', 'Contacted', '', '', ''],
        ['', '12345', 'Contacted', '', '', ''],
        ['', '9123456780', 'Contacted', '', '', ''],
        ['', '', 'Contacted', '', '', ''],
        [$lead->reference, '', '', '', '', ''],
        [$lead->reference, '', 'Sanctioned', '', '', ''],
        [$lead->reference, '', 'Assigned', '', '', ''],
        [$lead->reference, '', '', 'Lost', '', ''],
        [$inLms->reference, '', 'Contacted', '', '', ''],
        [$erased->reference, '', 'Contacted', '', '', ''],
        [$lead->reference, '', 'Approved', '', 'a lot', ''],
        [$lead->reference, '', 'Approved', '', '-5,000', ''],
        [$lead->reference, '', 'Contacted', '', '', 'soon'],
        [$lead->reference, '', 'Contacted', '', '', '30/11/2026'],
        [$lead->reference, '', 'Contacted', '', '', '16/12/2026'],
        ['', '9000000001', 'Contacted', '', '75,000', ''],
    ]);

    expect($import)->toMatchArray(['total_rows' => 16, 'recorded_rows' => 1, 'failed_rows' => 15])
        ->and($import->errors)->toBe([
            ['row' => 2, 'message' => 'No lead has the reference FH-00-000000.'],
            ['row' => 3, 'message' => 'The mobile number is not a valid Indian mobile number.'],
            ['row' => 4, 'message' => 'Several leads have this mobile number ('.$shared[3]->reference.', '.$shared[2]->reference.', '.$shared[1]->reference.', …): give the lead reference.'],
            ['row' => 5, 'message' => 'No lead reference, mobile number or email.'],
            ['row' => 6, 'message' => 'No step reached or outcome.'],
            ['row' => 7, 'message' => '"Sanctioned" is not a step: use Contacted, Qualified, Application, In process, Approved, Disbursed.'],
            ['row' => 8, 'message' => '"Assigned" is not a step: use Contacted, Qualified, Application, In process, Approved, Disbursed.'],
            ['row' => 9, 'message' => '"Lost" is not an outcome: use Not Interested, Not Eligible, Not Approved, Dropped, Carry Forward, On Hold.'],
            ['row' => 10, 'message' => "Lead {$inLms->reference} is with the LMS, so its progress comes from there."],
            ['row' => 11, 'message' => "The customer's data on lead {$erased->reference} was erased, so it cannot change."],
            ['row' => 12, 'message' => '"a lot" is not an amount.'],
            ['row' => 13, 'message' => '"-5,000" is not an amount.'],
            ['row' => 14, 'message' => '"soon" is not a date.'],
            ['row' => 15, 'message' => "30 Nov 2026 is before lead {$lead->reference} arrived (01 Dec 2026)."],
            ['row' => 16, 'message' => 'The time cannot be in the future.'],
        ])
        ->and($lead->refresh()->lms_milestone)->toBe(LmsMilestone::Contacted)
        ->and(LeadLmsState::query()->count())->toBe(0);
});

it('keeps the first 100 problems', function () {
    $import = importOutcomes([['Reference', 'Status'], ...array_fill(0, 101, ['FH-00-000000', 'Contacted'])]);

    expect($import->failed_rows)->toBe(101)
        ->and($import->errors)->toHaveCount(OutcomeImportManager::MaxErrors);
});

it('finds leads only in the workspaces the member who uploaded the file sees', function () {
    $client = Workspace::factory()->create();
    $member = User::factory()->role(UserRole::Operations, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$client->id]);
    $visible = leadForOutcome(attributes: ['workspace_id' => $client->id]);
    $hidden = leadForOutcome();

    $import = outcomeFile([['Reference', 'Status'], [$visible->reference, 'Contacted'], [$hidden->reference, 'Contacted']], user: $member);
    $import->forceFill(['status' => ImportStatus::Queued])->save();

    $this->manager->process($import->fresh());

    expect($import->refresh()->errors)->toBe([['row' => 3, 'message' => "No lead has the reference {$hidden->reference}."]])
        ->and($hidden->refresh()->lms_milestone)->toBeNull()
        ->and(TenantContext::workspaceIds())->toBeNull();
});

it('refuses a mapping without the lead or the progress, or with a column used twice or missing', function (array $mapping, string $message) {
    $import = outcomeFile([['Reference', 'Status', 'Outcome'], ['FH-26-000001', 'Contacted', '']]);

    expect(fn () => $this->manager->start($import, $mapping, $this->user))->toThrow(ValidationException::class, $message)
        ->and($import->refresh()->status)->toBe(ImportStatus::AwaitingMapping);
})->with([
    'no lead' => [['milestone' => 'Status'], 'Choose the column that holds the lead reference, the mobile number or the email.'],
    'no progress' => [['reference' => 'Reference'], 'Choose the column that holds the step reached or the outcome.'],
    'column used twice' => [['reference' => 'Reference', 'milestone' => 'Status', 'outcome' => 'Status'], 'Map each column to one field only.'],
    'column not in the file' => [['reference' => 'Reference', 'milestone' => 'Stage'], 'These columns are not in the file: Stage.'],
]);

it('stops when the member who uploaded the file may no longer record progress', function () {
    $lead = leadForOutcome();
    $import = outcomeFile([['Reference', 'Status'], [$lead->reference, 'Contacted']]);
    $import->forceFill(['status' => ImportStatus::Queued])->save();
    Membership::query()->where('user_id', $this->user->id)->sole()->update(['role' => UserRole::Analyst]);

    $this->manager->process($import->fresh());

    expect($import->refresh())
        ->status->toBe(ImportStatus::Failed)
        ->error->toBe('The member who uploaded the file may no longer record sales progress.')
        ->file_path->toBeNull()
        ->and($lead->refresh()->lms_milestone)->toBeNull();
});

it('refuses a file with more rows than allowed', function () {
    config(['fynnhub.imports.max_rows' => 2]);
    $lead = leadForOutcome();

    $import = importOutcomes([['Reference', 'Status'], [$lead->reference, 'Contacted'], [$lead->reference, 'Qualified'], [$lead->reference, 'Application']]);

    expect($import)
        ->status->toBe(ImportStatus::Failed)
        ->error->toBe('The file has more than 2 rows. Split it into smaller files.');
});

it('marks the import failed when its job gives up', function () {
    $import = outcomeFile([['Reference', 'Status'], ['FH-26-000001', 'Contacted']]);
    $import->forceFill(['status' => ImportStatus::Processing])->save();

    $finished = OutcomeImport::factory()->create();

    (new ProcessOutcomeImport($import->id))->failed(new RuntimeException('Worker lost'));
    (new ProcessOutcomeImport($finished->id))->failed(new RuntimeException('Worker lost'));

    expect($import->refresh())->status->toBe(ImportStatus::Failed)->error->toBe('The import stopped: Worker lost')
        ->and($finished->refresh())->status->toBe(ImportStatus::Completed)->error->toBeNull();
});

it('deletes an import that is not running with its file, and keeps the progress it recorded', function () {
    $lead = leadForOutcome();
    $waiting = outcomeFile([['Reference', 'Status'], [$lead->reference, 'Contacted']]);
    $done = importOutcomes([['Reference', 'Status'], [$lead->reference, 'Qualified']], name: 'done.csv');
    $running = OutcomeImport::factory()->create(['status' => ImportStatus::Processing]);

    $this->manager->discard($waiting, $this->user);
    $this->manager->discard($done, $this->user);

    expect(OutcomeImport::query()->pluck('id')->all())->toBe([$running->id])
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and($lead->refresh()->lms_milestone)->toBe(LmsMilestone::Qualified)
        ->and(fn () => $this->manager->discard($running, $this->user))->toThrow(ValidationException::class, 'An import cannot be deleted while it is running.');
});
