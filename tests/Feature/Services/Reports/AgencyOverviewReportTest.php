<?php

use App\Enums\AgreementStatus;
use App\Enums\DeliverableStatus;
use App\Enums\DistributionStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ProjectStatus;
use App\Enums\ReviewStatus;
use App\Enums\UserRole;
use App\Models\ClientRequest;
use App\Models\Deliverable;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Lead;
use App\Models\Project;
use App\Models\ServiceAgreement;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Finance\ClientStatement;
use App\Services\Reports\AgencyOverviewReport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    $this->report = app(AgencyOverviewReport::class);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function agreementFor(string $client, array $attributes): Workspace
{
    $workspace = Workspace::factory()->create(['name' => $client]);
    ServiceAgreement::factory()->create(['workspace_id' => $workspace->id, ...$attributes]);

    return $workspace;
}

it('counts the clients kept, won and lost over the twelve months ending with the month', function () {
    $kept = agreementFor('Kept Co', ['status' => AgreementStatus::Active, 'starts_on' => '2025-06-01', 'ends_on' => null]);
    agreementFor('Lost Co', ['status' => AgreementStatus::Ended, 'starts_on' => '2025-03-01', 'ends_on' => '2026-06-30']);
    agreementFor('Won Co', ['status' => AgreementStatus::Active, 'starts_on' => '2026-09-01', 'ends_on' => null]);
    agreementFor('Paused Co', ['status' => AgreementStatus::Paused, 'starts_on' => '2025-01-01', 'ends_on' => null]);
    agreementFor('Draft Co', ['status' => AgreementStatus::Draft, 'starts_on' => '2025-01-01', 'ends_on' => null]);
    agreementFor('Ends on the last day Co', ['status' => AgreementStatus::Ended, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-17']);

    $retention = $this->report->retention(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'));

    expect($retention['from']->toDateString())->toBe('2026-01-01')
        ->and($retention['until']->toDateString())->toBe('2026-12-17')
        ->and($retention)->toMatchArray([
            'at_start' => 4,
            'at_end' => 4,
            'retained' => 3,
            'rate' => 75.0,
            'won' => ['Won Co'],
            'lost' => ['Lost Co'],
        ]);

    TenantContext::restrictToWorkspaces([$kept->id]);

    expect($this->report->retention(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata')))->toMatchArray(['at_start' => 1, 'retained' => 1, 'won' => [], 'lost' => []]);
});

it('ages what each client owes exactly as their statement does, with totals per currency', function () {
    $acme = Workspace::factory()->create(['name' => 'Acme']);
    $globex = Workspace::factory()->create(['name' => 'Globex']);
    $settled = Workspace::factory()->create(['name' => 'Settled']);
    $late = Invoice::factory()->create(['workspace_id' => $acme->id, 'status' => InvoiceStatus::Issued, 'issue_date' => '2026-10-01', 'due_date' => '2026-10-16', 'subtotal' => 40000, 'total' => 47200]);
    InvoicePayment::factory()->create(['invoice_id' => $late->id, 'amount' => 7200, 'received_on' => '2026-11-05']);
    Invoice::factory()->create(['workspace_id' => $acme->id, 'status' => InvoiceStatus::Issued, 'issue_date' => '2026-12-10', 'due_date' => '2026-12-25', 'subtotal' => 10000, 'total' => 11800]);
    Invoice::factory()->create(['workspace_id' => $acme->id, 'status' => InvoiceStatus::Draft, 'issue_date' => '2026-12-10', 'due_date' => '2026-12-25', 'subtotal' => 99000, 'total' => 99000]);
    Invoice::factory()->create(['workspace_id' => $globex->id, 'currency' => 'USD', 'status' => InvoiceStatus::Issued, 'issue_date' => '2026-11-01', 'due_date' => '2026-12-01', 'subtotal' => 2000, 'total' => 2000]);
    Invoice::factory()->create(['workspace_id' => $globex->id, 'status' => InvoiceStatus::Issued, 'issue_date' => '2026-08-01', 'due_date' => '2026-08-16', 'subtotal' => 5000, 'total' => 5000]);
    $paid = Invoice::factory()->create(['workspace_id' => $settled->id, 'status' => InvoiceStatus::Paid, 'issue_date' => '2026-11-01', 'due_date' => '2026-11-16', 'subtotal' => 3000, 'total' => 3000]);
    InvoicePayment::factory()->create(['invoice_id' => $paid->id, 'amount' => 3000, 'received_on' => '2026-11-10']);

    $receivables = $this->report->receivables();
    $today = CarbonImmutable::parse('2026-12-17', 'Asia/Kolkata');

    expect($receivables['rows']->map(fn (array $row): string => $row['workspace'].' '.$row['currency'])->all())->toBe(['Acme INR', 'Globex INR', 'Globex USD']);

    foreach ($receivables['rows'] as $row) {
        $statement = app(ClientStatement::class)->for(Workspace::query()->findOrFail($row['workspace_id']), $today, $today, $row['currency']);

        expect($row['ageing'])->toBe($statement['ageing'])
            ->and($row['balance'])->toBe($statement['closing']);
    }

    expect($receivables['rows']->first())->toMatchArray(['balance' => 51800.0])
        ->and($receivables['rows']->first()['ageing'])->toMatchArray(['not_due' => 11800.0, 'days_61_90' => 40000.0])
        ->and($receivables['totals']['INR'])->toMatchArray(['balance' => 56800.0])
        ->and($receivables['totals']['INR']['ageing'])->toMatchArray(['not_due' => 11800.0, 'days_61_90' => 40000.0, 'over_90' => 5000.0])
        ->and($receivables['totals']['USD']['ageing'])->toMatchArray(['days_1_30' => 2000.0]);
});

it('ages the leads still waiting for an outcome by days since received in the organization\'s calendar', function () {
    $client = Workspace::factory()->create(['name' => 'Acme']);
    $waiting = fn (string $receivedAt, array $attributes = []) => Lead::factory()->delivered()->create(['workspace_id' => $client->id, 'received_at' => CarbonImmutable::parse($receivedAt, 'Asia/Kolkata')->utc(), ...$attributes]);

    $waiting('2026-12-17 09:00');
    $waiting('2026-12-10 00:00');
    $waiting('2026-12-09 23:59');
    $waiting('2026-11-01 10:00', ['lms_outcome' => LmsOutcome::OnHold]);
    $waiting('2026-08-01 10:00', ['lms_milestone' => LmsMilestone::Approved]);
    $waiting('2026-12-15 10:00', ['distribution_status' => DistributionStatus::Pending]);
    $waiting('2026-12-15 10:00', ['lms_milestone' => LmsMilestone::Disbursed]);
    $waiting('2026-12-15 10:00', ['lms_outcome' => LmsOutcome::NotInterested]);
    $waiting('2026-12-15 10:00', ['review_status' => ReviewStatus::Rejected, 'distribution_status' => DistributionStatus::HeldForReview]);
    $waiting('2026-12-15 10:00', ['distribution_status' => DistributionStatus::NotDistributable]);
    $waiting('2026-12-15 10:00', ['distribution_status' => DistributionStatus::DuplicateInLms]);

    $row = $this->report->leadAgeing()->firstWhere('workspace_id', $client->id);

    expect($row)->toMatchArray([
        'workspace' => 'Acme',
        'ages' => ['days_0_7' => 3, 'days_8_30' => 1, 'days_31_90' => 1, 'over_90' => 1],
        'waiting' => 6,
        'not_with_lms' => 1,
    ]);
});

it('flags a client with anything late today and leaves the others on track', function () {
    $late = Workspace::factory()->create(['name' => 'Late Co']);
    $fine = Workspace::factory()->create(['name' => 'Fine Co']);
    Deliverable::factory()->status(DeliverableStatus::Assigned)->create(['workspace_id' => $late->id, 'due_on' => '2026-12-10']);
    Deliverable::factory()->status(DeliverableStatus::Approved)->create(['workspace_id' => $late->id, 'due_on' => '2026-12-10']);
    ClientRequest::factory()->create(['workspace_id' => $late->id, 'due_at' => now()->subDay()]);
    ClientRequest::factory()->create(['workspace_id' => $late->id, 'respond_by_at' => now()->subHour(), 'first_response_at' => null]);
    Project::factory()->create(['workspace_id' => $late->id, 'due_on' => '2026-12-01']);
    Project::factory()->status(ProjectStatus::Completed)->create(['workspace_id' => $late->id, 'due_on' => '2026-12-01']);
    Deliverable::factory()->status(DeliverableStatus::Assigned)->create(['workspace_id' => $fine->id, 'due_on' => '2026-12-20']);
    ClientRequest::factory()->create(['workspace_id' => $fine->id, 'respond_by_at' => now()->subHour(), 'first_response_at' => now()->subHours(2)]);

    $health = $this->report->deliveryHealth(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'))->keyBy('workspace');

    expect($health->get('Late Co'))->toMatchArray([
        'overdue_deliverables' => 1,
        'overdue_requests' => 1,
        'unanswered_requests' => 1,
        'overdue_projects' => 1,
        'on_track' => false,
    ])
        ->and($health->get('Fine Co'))->toMatchArray(['overdue_deliverables' => 0, 'unanswered_requests' => 0, 'on_track' => true])
        ->and($health->keys()->first())->toBe('Late Co');
});

it('sets the hours each client\'s agreements allot to members against the time they logged on the client', function () {
    $writer = User::factory()->role(UserRole::Operations)->create(['name' => 'Writer']);
    $editor = User::factory()->role(UserRole::Operations)->create(['name' => 'Editor']);
    $helper = User::factory()->role(UserRole::Operations)->create(['name' => 'Helper']);
    $acme = agreementFor('Acme', ['status' => AgreementStatus::Active, 'starts_on' => '2026-01-01', 'team' => [
        ['user_id' => $writer->id, 'role' => 'Writer', 'hours_per_month' => 20],
        ['user_id' => $editor->id, 'role' => 'Editor', 'hours_per_month' => 10],
    ]]);
    ServiceAgreement::factory()->create(['workspace_id' => $acme->id, 'status' => AgreementStatus::Active, 'starts_on' => '2026-06-01', 'team' => [['user_id' => $writer->id, 'role' => 'Writer', 'hours_per_month' => 5]]]);
    ServiceAgreement::factory()->create(['workspace_id' => $acme->id, 'status' => AgreementStatus::Ended, 'starts_on' => '2026-01-01', 'ends_on' => '2026-11-30', 'team' => [['user_id' => $writer->id, 'role' => 'Writer', 'hours_per_month' => 40]]]);
    $quiet = agreementFor('Quiet', ['status' => AgreementStatus::Active, 'starts_on' => '2026-01-01', 'team' => []]);
    TimeEntry::factory()->forClient($acme->id)->create(['user_id' => $writer->id, 'worked_on' => '2026-12-02', 'minutes' => 1200]);
    TimeEntry::factory()->forClient($acme->id)->create(['user_id' => $writer->id, 'worked_on' => '2026-12-09', 'minutes' => 600]);
    TimeEntry::factory()->forClient($acme->id)->create(['user_id' => $helper->id, 'worked_on' => '2026-12-03', 'minutes' => 90]);
    TimeEntry::factory()->forClient($acme->id)->create(['user_id' => $writer->id, 'worked_on' => '2026-11-28', 'minutes' => 999]);
    TimeEntry::factory()->create(['user_id' => $editor->id, 'worked_on' => '2026-12-02', 'minutes' => 300]);

    $allocation = $this->report->allocation(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'));

    expect($allocation->pluck('workspace')->all())->toBe(['Acme'])
        ->and($allocation->first())->toMatchArray(['allocated_minutes' => 2100, 'logged_minutes' => 1890])
        ->and($allocation->first()['members'])->toBe([
            ['user_id' => $editor->id, 'name' => 'Editor', 'allocated_minutes' => 600, 'logged_minutes' => 0],
            ['user_id' => $helper->id, 'name' => 'Helper', 'allocated_minutes' => 0, 'logged_minutes' => 90],
            ['user_id' => $writer->id, 'name' => 'Writer', 'allocated_minutes' => 1500, 'logged_minutes' => 1800],
        ]);

    TenantContext::restrictToWorkspaces([$quiet->id]);

    expect($this->report->allocation(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata')))->toBeEmpty();
});
