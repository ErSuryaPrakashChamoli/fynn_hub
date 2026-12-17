<?php

use App\Enums\AgreementStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\Plan;
use App\Enums\TaxMode;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\InvoiceNotification;
use App\Services\Finance\InvoiceDocument;
use App\Services\Finance\Invoicing;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

/**
 * GST billing from Maharashtra, numbered FE/…, due in 15 days, 18% by
 * default.
 *
 * @param  array<string, mixed>  $overrides
 */
function useGstBilling(array $overrides = []): void
{
    test()->organization->forceFill(['settings' => [...test()->organization->settings ?? [], 'billing' => [
        'legal_name' => 'FynnEdge Marketing LLP',
        'address' => "4th floor, Baner Road\nPune 411045",
        'tax_mode' => TaxMode::Gst->value,
        'tax_id' => '27AAPFU0939F1ZV',
        'state_code' => '27',
        'default_tax_rate' => 18,
        'default_sac_code' => '998361',
        'invoice_prefix' => 'FE',
        'payment_terms_days' => 15,
        'payment_instructions' => 'HDFC Bank, A/c 50200012345678, IFSC HDFC0001234',
        'currency' => 'INR',
        ...$overrides,
    ]]])->save();
}

function retainerInvoice(float $fee = 40000, ?Workspace $workspace = null): Invoice
{
    $invoice = Invoice::factory()->create([
        'workspace_id' => $workspace?->id ?? app(WorkspaceManager::class)->defaultFor(test()->organization->id)->id,
        'tax_mode' => TaxMode::Gst,
        'place_of_supply' => '27',
    ]);
    $invoice->lines()->create(['position' => 1, 'description' => 'Social media management — December 2026', 'quantity' => 1, 'unit_price' => $fee, 'tax_rate' => 18]);

    return app(Invoicing::class)->recalculate($invoice);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    useGstBilling();
    $this->invoicing = app(Invoicing::class);
    $this->finance = User::factory()->role(UserRole::Admin)->create();
});

it('issues a tax invoice: numbered for the financial year, dated, due, and with the parties kept as they were', function () {
    app(WorkspaceManager::class)->defaultFor($this->organization->id)->update(['legal_name' => 'Acme Housing Finance Ltd', 'billing_address' => 'Andheri East, Mumbai', 'tax_id' => '27AAACA1234A1ZK']);
    $invoice = $this->invoicing->issue(retainerInvoice(), 15, $this->finance);

    expect($invoice->only(['number', 'status', 'subtotal', 'tax_total', 'total']))->toBe([
        'number' => 'FE/26-27/0001',
        'status' => InvoiceStatus::Issued,
        'subtotal' => '40000.00',
        'tax_total' => '7200.00',
        'total' => '47200.00',
    ])
        ->and($invoice->issue_date->toDateString())->toBe('2026-12-15')
        ->and($invoice->due_date->toDateString())->toBe('2026-12-30')
        ->and($invoice->tax_breakdown)->toBe([
            ['label' => 'CGST', 'rate' => 9, 'amount' => '3600.00'],
            ['label' => 'SGST', 'rate' => 9, 'amount' => '3600.00'],
        ])
        ->and($invoice->seller)->toMatchArray(['name' => 'FynnEdge Marketing LLP', 'tax_id' => '27AAPFU0939F1ZV', 'state' => 'Maharashtra'])
        ->and($invoice->buyer)->toMatchArray(['name' => 'Acme Housing Finance Ltd', 'address' => 'Andheri East, Mumbai', 'tax_id' => '27AAACA1234A1ZK', 'state_code' => '27'])
        ->and(AuditLog::query()->where('action', 'invoice.issued')->sole()->user_id)->toBe($this->finance->id);

    useGstBilling(['legal_name' => 'Renamed LLP']);

    expect($invoice->fresh()->seller['name'])->toBe('FynnEdge Marketing LLP')
        ->and($this->invoicing->issue(retainerInvoice(), 15)->number)->toBe('FE/26-27/0002');
});

it('starts a new series each financial year, by the organization\'s calendar', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-31 23:30', 'Asia/Kolkata'));
    expect($this->invoicing->issue(retainerInvoice(), 15)->number)->toBe('FE/26-27/0001');

    $this->travelTo(CarbonImmutable::parse('2027-04-01 00:30', 'Asia/Kolkata'));
    expect($this->invoicing->issue(retainerInvoice(), 15)->number)->toBe('FE/27-28/0001');
});

it('numbers by calendar year without a prefix outside GST', function () {
    useGstBilling(['tax_mode' => TaxMode::Simple->value, 'tax_label' => 'VAT', 'invoice_prefix' => '', 'default_tax_rate' => 5]);

    $invoice = $this->invoicing->issue(retainerInvoice(1000), 15);

    expect($invoice->number)->toBe('2026/0001')
        ->and($invoice->place_of_supply)->toBeNull()
        ->and($invoice->tax_breakdown)->toBe([['label' => 'VAT', 'rate' => 18, 'amount' => '180.00']]);
});

it('keeps no tax rate on the invoices of an organization that charges no tax', function () {
    useGstBilling(['tax_mode' => TaxMode::None->value]);

    $invoice = $this->invoicing->issue(retainerInvoice(1000), 15);

    expect($invoice)->tax_total->toBe('0.00')->total->toBe('1000.00')->tax_breakdown->toBe([])
        ->and($invoice->lines()->sole()->tax_rate)->toBe('0.00');
});

it('charges IGST to a client registered in another state', function () {
    $client = Workspace::factory()->create(['tax_id' => '29AAGCB7383J1Z4']);
    $invoice = retainerInvoice(workspace: $client);
    $invoice->update(['place_of_supply' => $this->invoicing->defaultPlaceOfSupply($client)]);

    expect($this->invoicing->recalculate($invoice)->tax_breakdown)->toBe([['label' => 'IGST', 'rate' => 18, 'amount' => '7200.00']])
        ->and($invoice->place_of_supply)->toBe('29');
});

it('refuses to issue until billing details and the invoice are complete', function (Closure $arrange, string $message) {
    $invoice = retainerInvoice();
    $arrange($invoice);

    expect(fn () => $this->invoicing->issue($invoice, 15))->toThrow(ValidationException::class, $message)
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Draft)
        ->and($invoice->fresh()->number)->toBeNull();
})->with([
    'no GSTIN' => [fn () => useGstBilling(['tax_id' => null]), 'a valid GSTIN'],
    'a GSTIN with a typo' => [fn () => useGstBilling(['tax_id' => '27AAPFU0939F1ZW']), 'a valid GSTIN'],
    'a state other than the GSTIN\'s' => [fn () => useGstBilling(['state_code' => '29']), 'the state your GSTIN is registered in'],
    'no address' => [fn () => useGstBilling(['address' => '']), 'address'],
    'no place of supply' => [fn (Invoice $invoice) => $invoice->update(['place_of_supply' => null]), 'place of supply'],
    'a client tax ID that is not a GSTIN' => [fn (Invoice $invoice) => $invoice->workspace->update(['tax_id' => 'ACME-123']), 'not a valid GSTIN'],
    'nothing to charge' => [fn (Invoice $invoice) => $invoice->lines()->update(['unit_price' => 0]), 'at least one line with an amount'],
]);

it('never changes or reissues an issued invoice', function () {
    $invoice = $this->invoicing->issue(retainerInvoice(), 15);

    expect(fn () => $this->invoicing->recalculate($invoice))->toThrow(ValidationException::class, 'Only a draft')
        ->and(fn () => $this->invoicing->issue($invoice, 15))->toThrow(ValidationException::class, 'already been issued');
});

it('takes payments up to the balance, marks the invoice paid, and reopens it when a payment is removed', function () {
    $invoice = $this->invoicing->issue(retainerInvoice(), 15);
    $today = CarbonImmutable::today('Asia/Kolkata');

    $first = $this->invoicing->recordPayment($invoice, '20000', $today, PaymentMethod::Upi, 'UTR123', null, $this->finance);
    expect($invoice->fresh())->status->toBe(InvoiceStatus::Issued)->amount_paid->toBe('20000.00')
        ->and($invoice->fresh()->balance())->toBe(27200.0)
        ->and(app(InvoiceDocument::class)->data($invoice->fresh()))->paid->toBe('₹20,000.00')->balance->toBe('₹27,200.00');

    expect(fn () => $this->invoicing->recordPayment($invoice, '27200.01', $today, PaymentMethod::Upi))->toThrow(ValidationException::class, 'no more than the balance of INR 27200.00')
        ->and(fn () => $this->invoicing->recordPayment($invoice, '100', $today->addDay(), PaymentMethod::Upi))->toThrow(ValidationException::class, 'between the issue date and today')
        ->and(fn () => $this->invoicing->recordPayment($invoice, '100', $today->subDay(), PaymentMethod::Upi))->toThrow(ValidationException::class, 'between the issue date and today')
        ->and(fn () => $this->invoicing->recordPayment($invoice, '0', $today, PaymentMethod::Upi))->toThrow(ValidationException::class, 'above zero');

    $this->invoicing->recordPayment($invoice, '27200', $today, PaymentMethod::BankTransfer);
    expect($invoice->fresh())->status->toBe(InvoiceStatus::Paid)->amount_paid->toBe('47200.00')
        ->and(fn () => $this->invoicing->recordPayment($invoice, '1', $today, PaymentMethod::Upi))->toThrow(ValidationException::class, 'not fully paid');

    $this->invoicing->removePayment($first);
    expect($invoice->fresh())->status->toBe(InvoiceStatus::Issued)->amount_paid->toBe('27200.00')
        ->and($invoice->payments()->count())->toBe(1);
});

it('voids an issued invoice nothing was paid against, keeping its number', function () {
    $paid = $this->invoicing->issue(retainerInvoice(), 15);
    $this->invoicing->recordPayment($paid, '100', CarbonImmutable::today('Asia/Kolkata'), PaymentMethod::Cash);
    $unpaid = $this->invoicing->issue(retainerInvoice(), 15);

    expect(fn () => $this->invoicing->void($paid, 'Wrong client'))->toThrow(ValidationException::class, 'no payments recorded')
        ->and(fn () => $this->invoicing->void(retainerInvoice(), 'Draft'))->toThrow(ValidationException::class, 'Only an issued invoice');

    $voided = $this->invoicing->void($unpaid, 'Billed the wrong month', $this->finance);

    expect($voided->only(['status', 'number', 'void_reason']))->toBe(['status' => InvoiceStatus::Void, 'number' => 'FE/26-27/0002', 'void_reason' => 'Billed the wrong month'])
        ->and(AuditLog::query()->where('action', 'invoice.voided')->sole()->properties)->toBe(['reason' => 'Billed the wrong month'])
        ->and($this->invoicing->issue(retainerInvoice(), 15)->number)->toBe('FE/26-27/0003');
});

it('prepares one draft per retainer and month, again only after a void', function () {
    $service = Service::factory()->create(['name' => 'Social media management']);
    $retainer = ServiceAgreement::factory()->create(['service_id' => $service->id, 'package_name' => 'Growth', 'monthly_fee' => 40000]);
    ServiceAgreement::factory()->create(['monthly_fee' => null]);
    ServiceAgreement::factory()->create(['status' => AgreementStatus::Paused]);
    ServiceAgreement::factory()->create(['starts_on' => '2027-01-01']);
    ServiceAgreement::factory()->create(['starts_on' => '2026-10-01', 'ends_on' => '2026-11-30', 'status' => AgreementStatus::Active]);
    $december = CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata');

    expect($this->invoicing->prepareRetainers($december, $this->finance))->toBe(1)
        ->and($this->invoicing->prepareRetainers($december))->toBe(0);

    $draft = Invoice::query()->sole();
    expect($draft->only(['service_agreement_id', 'status', 'currency', 'total', 'place_of_supply']))->toBe([
        'service_agreement_id' => $retainer->id, 'status' => InvoiceStatus::Draft, 'currency' => 'INR', 'total' => '47200.00', 'place_of_supply' => '27',
    ])
        ->and($draft->period_start->toDateString())->toBe('2026-12-01')
        ->and($draft->lines()->sole()->only(['description', 'sac_code', 'tax_rate', 'service_agreement_id']))->toBe(['description' => 'Social media management Growth — December 2026', 'sac_code' => '998361', 'tax_rate' => '18.00', 'service_agreement_id' => $retainer->id]);

    $this->invoicing->void($this->invoicing->issue($draft, 15), 'Fee changed');

    expect($this->invoicing->prepareRetainers($december))->toBe(1)
        ->and($this->invoicing->prepareRetainers($december->addMonth()))->toBe(2);
});

it('drafts each organization\'s retainers monthly from the command and tells its finance managers', function () {
    Notification::fake();
    $retainer = ServiceAgreement::factory()->create(['monthly_fee' => 40000]);
    $operations = User::factory()->role(UserRole::Operations)->create();
    $business = Organization::factory()->plan(Plan::Business)->create();
    TenantContext::run($business, fn () => ServiceAgreement::factory()->create(['monthly_fee' => 25000]));

    $this->artisan('fynnhub:prepare-retainers')->assertSuccessful();
    $this->artisan('fynnhub:prepare-retainers', ['--month' => '2026-12'])->assertSuccessful();

    expect(Invoice::query()->sole())->service_agreement_id->toBe($retainer->id)->status->toBe(InvoiceStatus::Draft)
        ->and(TenantContext::run($business, fn () => Invoice::query()->count()))->toBe(0);
    Notification::assertSentToTimes($this->finance, DatabaseNotification::class, 1);
    Notification::assertNotSentTo($operations, DatabaseNotification::class);

    $this->artisan('fynnhub:prepare-retainers', ['--month' => 'December'])->assertExitCode(2);
});

it('bills a charge agreed with the client at the agreed price, only on a draft and only from this client\'s agreements in the invoice\'s currency', function () {
    $workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $charges = ['additional_charges' => [['description' => 'Extra reel', 'amount' => '5000'], ['description' => 'Rush delivery', 'amount' => '2000']]];
    $agreed = ServiceAgreement::factory()->create(['workspace_id' => $workspace->id, ...$charges]);
    $otherClients = ServiceAgreement::factory()->create(['workspace_id' => Workspace::factory()->create()->id, ...$charges]);
    ServiceAgreement::factory()->create(['workspace_id' => $workspace->id, 'currency' => 'USD', ...$charges]);
    ServiceAgreement::factory()->create(['workspace_id' => $workspace->id, 'status' => AgreementStatus::Draft, ...$charges]);
    $draft = Invoice::factory()->create(['workspace_id' => $workspace->id, 'tax_mode' => TaxMode::Gst, 'place_of_supply' => '27']);

    expect(array_keys($this->invoicing->agreedCharges($draft)))->toBe(["{$agreed->id}:0", "{$agreed->id}:1"]);

    $line = $this->invoicing->addAgreedCharge($draft, "{$agreed->id}:0", 2, $this->finance);

    expect($line->only(['quantity', 'unit_price', 'tax_rate', 'sac_code', 'service_agreement_id']))->toBe(['quantity' => '2.00', 'unit_price' => '5000.00', 'tax_rate' => '18.00', 'sac_code' => '998361', 'service_agreement_id' => $agreed->id])
        ->and($line->description)->toStartWith('Extra reel (')
        ->and($draft->fresh()->total)->toBe('11800.00')
        ->and(fn () => $this->invoicing->addAgreedCharge($draft, "{$otherClients->id}:0", 1))->toThrow(ValidationException::class, 'Choose a charge agreed with this client')
        ->and(fn () => $this->invoicing->addAgreedCharge($draft, "{$agreed->id}:1", 0))->toThrow(ValidationException::class, 'Give a quantity above 0');

    $this->invoicing->issue($draft->fresh(), 15);

    expect(fn () => $this->invoicing->addAgreedCharge($draft, "{$agreed->id}:1", 1))->toThrow(ValidationException::class, 'only be added to a draft');
});

it('emails an issued invoice to the client\'s portal users and other addresses', function () {
    Notification::fake();
    $client = Workspace::factory()->create();
    $portalUser = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $portalUser->id)->sole()->workspaces()->sync([$client->id]);
    $otherClientUser = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $otherClientUser->id)->sole()->workspaces()->sync([Workspace::factory()->create()->id]);
    $draft = retainerInvoice(workspace: $client);

    expect(fn () => $this->invoicing->send($draft, ['accounts@client.example']))->toThrow(ValidationException::class, 'Only an issued invoice');

    $invoice = $this->invoicing->issue($draft, 15);
    $sent = $this->invoicing->send($invoice, ['Accounts@Client.example', 'not-an-address', mb_strtoupper($portalUser->email)], $this->finance);

    expect($sent)->toBe(2)
        ->and($invoice->fresh()->sent_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'invoice.sent')->sole()->properties)->toBe(['recipients' => 2]);
    Notification::assertSentTo($portalUser, InvoiceNotification::class, fn (InvoiceNotification $notification): bool => str_contains((string) $notification->url, '/invoices/'.$invoice->id));
    Notification::assertNotSentTo($otherClientUser, InvoiceNotification::class);
    Notification::assertSentOnDemand(InvoiceNotification::class, fn (InvoiceNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'accounts@client.example' && $notification->url === null);
});

it('refuses to send when nobody can receive the invoice', function () {
    $invoice = $this->invoicing->issue(retainerInvoice(workspace: Workspace::factory()->create()), 15);

    expect(fn () => $this->invoicing->send($invoice))->toThrow(ValidationException::class, 'no portal users');
});

it('puts the whole invoice in the email, with the portal link only for portal users', function () {
    $invoice = $this->invoicing->issue(retainerInvoice(), 15);
    $portalUser = User::factory()->create();

    $html = (string) (new InvoiceNotification($invoice, 'https://hub.example/invoices/1'))->toMail($portalUser)->render();
    $external = (string) (new InvoiceNotification($invoice, null))->toMail(new AnonymousNotifiable)->render();

    expect($html)->toContain('Tax invoice', 'FE/26-27/0001', 'FynnEdge Marketing LLP', 'CGST 9%', '₹47,200.00', 'HDFC0001234', 'https://hub.example/invoices/1')
        ->and($external)->toContain('₹47,200.00')->not->toContain('View this invoice in your account');
});

it('counts an unpaid invoice overdue from the day after it is due, in the organization\'s calendar', function () {
    $invoice = $this->invoicing->issue(retainerInvoice(), 0);
    $paid = $this->invoicing->issue(retainerInvoice(), 0);
    $this->invoicing->recordPayment($paid, $paid->total, CarbonImmutable::today('Asia/Kolkata'), PaymentMethod::Upi);

    $this->travelTo(CarbonImmutable::parse('2026-12-15 23:59', 'Asia/Kolkata'));
    expect($invoice->fresh()->isOverdue())->toBeFalse()
        ->and(Invoice::query()->overdue()->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 00:01', 'Asia/Kolkata'));
    expect($invoice->fresh()->isOverdue())->toBeTrue()
        ->and($paid->fresh()->isOverdue())->toBeFalse()
        ->and(Invoice::query()->overdue()->pluck('id')->all())->toBe([$invoice->id]);
});
