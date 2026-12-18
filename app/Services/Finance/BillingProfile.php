<?php

namespace App\Services\Finance;

use App\Enums\TaxMode;
use App\Models\Organization;
use App\Support\Finance\Gstin;
use App\Support\Finance\GstStates;
use App\Support\Tenancy\TenantContext;

/**
 * The organization's billing details, kept in `settings.billing`: who
 * invoices (legal name, address, tax ID, state), how invoices are taxed
 * and numbered, how credit notes are numbered (their own series, "CN"
 * unless set), the currency (the organization's unless set), payment terms and payment instructions, and whether clients
 * are reminded of overdue invoices.
 */
final readonly class BillingProfile
{
    public function __construct(
        public ?string $legalName,
        public ?string $address,
        public ?string $taxId,
        public ?string $stateCode,
        public TaxMode $taxMode,
        public string $taxLabel,
        public float $defaultTaxRate,
        public ?string $defaultSacCode,
        public string $invoicePrefix,
        public string $creditNotePrefix,
        public int $paymentTermsDays,
        public ?string $paymentInstructions,
        public string $currency,
        public bool $sendsOverdueReminders = false,
    ) {}

    public static function for(?Organization $organization): self
    {
        $billing = (array) ($organization?->settings['billing'] ?? []);
        $text = fn (string $key, int $length): ?string => filled($billing[$key] ?? null) ? mb_substr(trim((string) $billing[$key]), 0, $length) : null;

        return new self(
            legalName: $text('legal_name', 200) ?? $organization?->name,
            address: $text('address', 1000),
            taxId: $text('tax_id', 30),
            stateCode: GstStates::code($billing['state_code'] ?? null),
            taxMode: TaxMode::tryFrom((string) ($billing['tax_mode'] ?? '')) ?? TaxMode::None,
            taxLabel: $text('tax_label', 20) ?? 'Tax',
            defaultTaxRate: is_numeric($billing['default_tax_rate'] ?? null) ? max(0.0, min(100.0, (float) $billing['default_tax_rate'])) : 0.0,
            defaultSacCode: $text('default_sac_code', 10),
            invoicePrefix: self::prefix($billing['invoice_prefix'] ?? null),
            creditNotePrefix: self::prefix($billing['credit_note_prefix'] ?? null) ?: 'CN',
            paymentTermsDays: is_numeric($billing['payment_terms_days'] ?? null) ? max(0, min(365, (int) $billing['payment_terms_days'])) : 15,
            paymentInstructions: $text('payment_instructions', 2000),
            currency: preg_match('/^[A-Z]{3}$/', (string) ($billing['currency'] ?? '')) === 1 ? (string) $billing['currency'] : ($organization?->currency() ?? (string) config('fynnhub.default_currency')),
            sendsOverdueReminders: (bool) ($billing['overdue_reminders'] ?? false),
        );
    }

    /**
     * The currency the current organization charges its clients in.
     */
    public static function currentCurrency(): string
    {
        return self::for(TenantContext::organization())->currency;
    }

    /**
     * What must be filled in before an invoice can be issued.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = [];

        if (blank($this->legalName)) {
            $missing[] = 'legal name';
        }

        if (blank($this->address)) {
            $missing[] = 'address';
        }

        if ($this->taxMode === TaxMode::Gst) {
            if (! Gstin::isValid($this->taxId)) {
                $missing[] = 'a valid GSTIN';
            } elseif ($this->stateCode !== Gstin::stateCode($this->taxId)) {
                $missing[] = 'the state your GSTIN is registered in';
            }
        }

        return $missing;
    }

    /**
     * The details printed on an invoice as the seller, kept with it at
     * issue.
     *
     * @return array{name: ?string, address: ?string, tax_id: ?string, state_code: ?string, state: ?string, payment_instructions: ?string}
     */
    public function snapshot(): array
    {
        return [
            'name' => $this->legalName,
            'address' => $this->address,
            'tax_id' => $this->taxId === null ? null : ($this->taxMode === TaxMode::Gst ? Gstin::normalise($this->taxId) : $this->taxId),
            'state_code' => $this->stateCode,
            'state' => GstStates::name($this->stateCode),
            'payment_instructions' => $this->paymentInstructions,
        ];
    }

    /**
     * A number prefix: letters and digits, upper case, at most five.
     */
    private static function prefix(mixed $value): string
    {
        return mb_substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $value) ?? ''), 0, 5);
    }
}
