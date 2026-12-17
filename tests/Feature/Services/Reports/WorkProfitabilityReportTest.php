<?php

use App\Enums\InvoiceStatus;
use App\Enums\ProjectStatus;
use App\Models\CreditNote;
use App\Models\Deliverable;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Service;
use App\Models\ServiceAgreement;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Finance\Invoicing;
use App\Services\Reports\ProfitabilityReport;
use App\Services\Reports\WorkProfitabilityReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    $this->client = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
    $this->social = ServiceAgreement::factory()->create(['workspace_id' => $this->client->id, 'service_id' => Service::factory()->create(['name' => 'Social media management'])->id]);
    $this->seo = ServiceAgreement::factory()->create(['workspace_id' => $this->client->id, 'service_id' => Service::factory()->create(['name' => 'SEO'])->id]);
    $this->member = User::factory()->create();
    $this->report = app(WorkProfitabilityReport::class);
});

/**
 * An issued invoice for the client with the given lines (no tax), each
 * [amount, agreement or null].
 *
 * @param  list<array{0: float, 1: ?ServiceAgreement}>  $lines
 * @param  array<string, mixed>  $attributes
 */
function profitInvoice(array $lines, array $attributes = []): Invoice
{
    $invoice = Invoice::factory()->create(['workspace_id' => test()->client->id, ...array_diff_key($attributes, ['status' => true, 'issue_date' => true])]);

    foreach ($lines as $position => [$amount, $agreement]) {
        $invoice->lines()->create(['position' => $position + 1, 'service_agreement_id' => $agreement?->id, 'description' => 'Work', 'quantity' => 1, 'unit_price' => $amount, 'tax_rate' => 0]);
    }

    app(Invoicing::class)->recalculate($invoice);
    $invoice->forceFill(['status' => $attributes['status'] ?? InvoiceStatus::Issued, 'number' => 'FE/'.fake()->unique()->numerify('####'), 'issue_date' => $attributes['issue_date'] ?? '2026-12-05'])->save();

    return $invoice->fresh();
}

function profitCredit(Invoice $invoice, float $amount, string $issuedOn = '2026-12-12'): void
{
    $note = CreditNote::factory()->create(['invoice_id' => $invoice->id, 'issue_date' => $issuedOn, 'subtotal' => $amount, 'total' => $amount]);
    $note->lines()->create(['organization_id' => $invoice->organization_id, 'invoice_line_id' => $invoice->lines()->first()->id, 'description' => 'Credit', 'tax_rate' => 0, 'amount' => $amount, 'tax_amount' => 0]);
}

it('splits a month\'s client margins by service, adding up to the clients\' totals', function () {
    $retainer = profitInvoice([[40000, null]], ['service_agreement_id' => $this->social->id]);
    profitCredit($retainer, 1000);
    profitInvoice([[5000, null], [3000, $this->seo]]);
    profitInvoice([[9000, null]], ['service_agreement_id' => $this->social->id, 'status' => InvoiceStatus::Void]);
    profitInvoice([[700, null]], ['service_agreement_id' => $this->social->id, 'currency' => 'USD']);
    profitInvoice([[6000, null]], ['service_agreement_id' => $this->social->id, 'issue_date' => '2026-11-30']);
    $socialPost = Deliverable::factory()->create(['workspace_id' => $this->client->id, 'service_agreement_id' => $this->social->id]);
    TimeEntry::factory()->forClient($this->client->id, 600)->create(['user_id' => $this->member->id, 'deliverable_id' => $socialPost->id, 'worked_on' => '2026-12-10', 'minutes' => 120]);
    TimeEntry::factory()->forClient($this->client->id, 600)->create(['user_id' => $this->member->id, 'worked_on' => '2026-12-11', 'minutes' => 60]);
    Expense::factory()->create(['workspace_id' => $this->client->id, 'service_agreement_id' => $this->seo->id, 'amount' => 2360, 'tax_amount' => 360, 'spent_on' => '2026-12-09']);
    Expense::factory()->create(['workspace_id' => $this->client->id, 'amount' => 500, 'spent_on' => '2026-12-09']);
    Expense::factory()->create(['amount' => 999, 'spent_on' => '2026-12-09']);

    $month = CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata');
    $rows = $this->report->byService($month)['rows'];

    expect($rows->map(fn (array $row): array => [$row['service'], $row['revenue'], $row['minutes'], $row['time_cost'], $row['expenses'], $row['margin']])->all())->toBe([
        ['Social media management', 39000.0, 120, 1200.0, 0.0, 37800.0],
        ['SEO', 3000.0, 0, 0.0, 2000.0, 1000.0],
        ['Not tied to a service', 5000.0, 60, 600.0, 500.0, 3900.0],
    ]);

    $clients = app(ProfitabilityReport::class)->forMonth($month)['totals'];
    expect([$rows->sum('revenue'), $rows->sum('time_cost'), $rows->sum('expenses'), $rows->sum('margin')])
        ->toBe([$clients['revenue'], $clients['time_cost'], $clients['expenses'], $clients['margin']]);
});

it('shows what each project has earned from its milestones and cost so far', function () {
    $project = Project::factory()->create(['workspace_id' => $this->client->id, 'name' => 'Diwali campaign', 'budget' => 25000]);
    Project::factory()->status(ProjectStatus::Cancelled)->create(['workspace_id' => $this->client->id, 'name' => 'Dropped idea']);
    $invoice = profitInvoice([[20000, null]], ['issue_date' => '2026-10-15']);
    ProjectMilestone::factory()->completed()->create(['project_id' => $project->id, 'amount' => 20000, 'invoice_id' => $invoice->id]);
    profitCredit($invoice, 2000, '2026-11-02');
    TimeEntry::factory()->forClient($this->client->id, 600)->create(['user_id' => $this->member->id, 'project_id' => $project->id, 'worked_on' => '2026-10-10', 'minutes' => 300]);
    Expense::factory()->create(['workspace_id' => $this->client->id, 'project_id' => $project->id, 'amount' => 1000, 'spent_on' => '2026-10-12']);

    $rows = $this->report->byProject()['rows'];

    expect($rows)->toHaveCount(1)
        ->and($rows->sole())->project->toBe('Diwali campaign')->budget->toBe(25000.0)
        ->revenue->toBe(18000.0)->minutes->toBe(300)->time_cost->toBe(3000.0)->expenses->toBe(1000.0)->margin->toBe(14000.0)->margin_rate->toBe(77.8);
});
