<?php

use App\Enums\InvoiceStatus;
use App\Enums\UserRole;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Reports\ProfitabilityReport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

/**
 * An invoice already issued on a day, with its subtotal and tax.
 */
function issuedInvoice(Workspace $client, string $issued, float $subtotal, string $currency = 'INR', InvoiceStatus $status = InvoiceStatus::Issued): Invoice
{
    return Invoice::factory()->create([
        'workspace_id' => $client->id, 'status' => $status, 'number' => 'INV/'.fake()->unique()->numberBetween(1, 9999), 'currency' => $currency,
        'issue_date' => $issued, 'subtotal' => $subtotal, 'tax_total' => round($subtotal * 0.18, 2), 'total' => round($subtotal * 1.18, 2),
    ]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Asia/Kolkata'));
    $this->acme = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
    $this->beta = Workspace::factory()->create(['name' => 'Beta Motors']);
    $this->member = User::factory()->role(UserRole::AccountManager)->create();
});

it('works out each client\'s revenue, costs and margin for the month, in the billing currency', function () {
    issuedInvoice($this->acme, '2026-12-01', 40000);
    issuedInvoice($this->acme, '2026-12-31', 10000, status: InvoiceStatus::Paid);
    issuedInvoice($this->acme, '2026-11-30', 99999);
    issuedInvoice($this->acme, '2027-01-01', 99999);
    issuedInvoice($this->acme, '2026-12-05', 5000, status: InvoiceStatus::Void);
    issuedInvoice($this->acme, '2026-12-06', 700, currency: 'USD');
    Invoice::factory()->create(['workspace_id' => $this->acme->id, 'subtotal' => 8000]);
    TimeEntry::factory()->forClient($this->acme->id, 600)->create(['user_id' => $this->member->id, 'worked_on' => '2026-12-02', 'minutes' => 1500]);
    TimeEntry::factory()->forClient($this->acme->id, 900.5)->create(['user_id' => $this->member->id, 'worked_on' => '2026-12-31', 'minutes' => 20]);
    TimeEntry::factory()->forClient($this->acme->id)->create(['user_id' => $this->member->id, 'worked_on' => '2026-12-03', 'minutes' => 45]);
    TimeEntry::factory()->forClient($this->acme->id, 600)->create(['user_id' => $this->member->id, 'worked_on' => '2026-11-30', 'minutes' => 600]);
    TimeEntry::factory()->forClient($this->acme->id, 600)->create(['user_id' => $this->member->id, 'worked_on' => '2027-01-01', 'minutes' => 600]);
    Expense::factory()->billableTo($this->acme->id)->create(['spent_on' => '2026-11-30', 'amount' => 999]);
    Expense::factory()->billableTo($this->acme->id)->create(['spent_on' => '2027-01-01', 'amount' => 999]);
    Expense::factory()->billableTo($this->acme->id)->create(['spent_on' => '2026-12-10', 'amount' => 11800, 'tax_amount' => 1800]);
    Expense::factory()->billableTo($this->acme->id)->create(['spent_on' => '2026-12-11', 'amount' => 50, 'currency' => 'USD']);

    $report = app(ProfitabilityReport::class)->forMonth(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'));

    expect($report['currency'])->toBe('INR')
        ->and($report['rows']->firstWhere('workspace', 'Acme Housing Finance'))->toBe([
            'workspace_id' => $this->acme->id,
            'workspace' => 'Acme Housing Finance',
            'revenue' => 50000.0,
            'minutes' => 1565,
            'uncosted_minutes' => 45,
            'time_cost' => 15300.17,
            'expenses' => 10000.0,
            'margin' => 24699.83,
            'margin_rate' => 49.4,
        ])
        ->and($report['rows']->firstWhere('workspace', 'Beta Motors'))->toMatchArray(['revenue' => 0.0, 'minutes' => 0, 'margin' => 0.0])
        ->and($report['rows']->firstWhere('workspace', 'Beta Motors')['margin_rate'])->toBeNull()
        ->and($report['other_currencies'])->toBe(['invoices' => 1, 'expenses' => 1])
        ->and($report['totals'])->toMatchArray(['revenue' => 50000.0, 'margin' => 24699.83, 'margin_rate' => 49.4]);
});

it('shows the organization\'s own time and expenses apart, and what is left once they are paid', function () {
    issuedInvoice($this->acme, '2026-12-01', 40000);
    TimeEntry::factory()->create(['user_id' => $this->member->id, 'worked_on' => '2026-12-04', 'minutes' => 120, 'hourly_cost' => 500, 'cost_currency' => 'INR']);
    Expense::factory()->create(['spent_on' => '2026-12-04', 'amount' => 1180, 'tax_amount' => 180]);

    $report = app(ProfitabilityReport::class)->forMonth(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'));

    expect($report['overhead'])->toBe(['minutes' => 120, 'uncosted_minutes' => 0, 'time_cost' => 1000.0, 'expenses' => 1000.0])
        ->and($report['totals']['margin'])->toBe(40000.0)
        ->and($report['net'])->toBe(38000.0);
});

it('shows a member limited to some clients only theirs, without the organization\'s overhead', function () {
    issuedInvoice($this->acme, '2026-12-01', 40000);
    issuedInvoice($this->beta, '2026-12-01', 30000);
    TimeEntry::factory()->forClient($this->beta->id, 600)->create(['user_id' => $this->member->id, 'worked_on' => '2026-12-02', 'minutes' => 60]);
    Expense::factory()->create(['spent_on' => '2026-12-04']);
    issuedInvoice($this->beta, '2026-12-02', 500, currency: 'USD');
    Expense::factory()->billableTo($this->beta->id)->create(['spent_on' => '2026-12-04', 'amount' => 50, 'currency' => 'USD']);
    TenantContext::restrictToWorkspaces([$this->acme->id]);

    $report = app(ProfitabilityReport::class)->forMonth(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'));

    expect($report['rows']->pluck('workspace')->all())->toBe(['Acme Housing Finance'])
        ->and($report['overhead'])->toBeNull()
        ->and($report['net'])->toBeNull()
        ->and($report['other_currencies'])->toBe(['invoices' => 0, 'expenses' => 0])
        ->and($report['totals'])->toMatchArray(['revenue' => 40000.0, 'minutes' => 0]);
});
