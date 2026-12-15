<?php

namespace App\Services\Clients;

use App\Enums\ChargeFrequency;
use App\Enums\ProposalStatus;
use App\Enums\TaxMode;
use App\Models\Proposal;
use App\Models\ProposalLine;
use App\Services\Finance\BillingProfile;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Number;

/**
 * What a proposal shows, on screen, on the client's page, on paper and in
 * email: who it is from and for, the monthly and one-time lines with
 * their totals in the proposal's currency, and the terms.
 */
class ProposalDocument
{
    /**
     * @return array{title: string, status: ProposalStatus, expired: bool, from: array{name: string, address: ?string}, client: string, date: string, valid_until: string, starts_on: ?string, introduction: ?string, monthly: list<array{description: string, quantity: string, unit_price: string, amount: string}>, one_time: list<array{description: string, quantity: string, unit_price: string, amount: string}>, monthly_total: ?string, one_time_total: ?string, tax_note: ?string, terms: ?string}
     */
    public function data(Proposal $proposal): array
    {
        $proposal->loadMissing(['lines', 'workspace', 'prospect', 'organization']);
        $organization = $proposal->organization ?? TenantContext::organization();
        $profile = BillingProfile::for($organization);
        $money = fn (mixed $amount): string => Number::currency((float) $amount, $proposal->currency, 'en_IN');
        $rows = fn (ChargeFrequency $frequency): array => $proposal->lines
            ->filter(fn (ProposalLine $line): bool => $line->frequency === $frequency)
            ->map(fn (ProposalLine $line): array => [
                'description' => $line->description,
                'quantity' => rtrim(rtrim((string) $line->quantity, '0'), '.'),
                'unit_price' => $money($line->unit_price),
                'amount' => $money($line->amount),
            ])
            ->values()
            ->all();
        $monthly = $rows(ChargeFrequency::Monthly);
        $oneTime = $rows(ChargeFrequency::OneTime);

        return [
            'title' => $proposal->title,
            'status' => $proposal->status,
            'expired' => $proposal->isExpired(),
            'from' => ['name' => (string) ($profile->legalName ?: $organization?->name), 'address' => $profile->address],
            'client' => $proposal->clientName(),
            'date' => ($proposal->sent_at?->toImmutable() ?? CarbonImmutable::now())->setTimezone(TenantContext::timezone())->format('d M Y'),
            'valid_until' => $proposal->valid_until->format('d M Y'),
            'starts_on' => $proposal->starts_on?->format('d M Y'),
            'introduction' => $proposal->introduction,
            'monthly' => $monthly,
            'one_time' => $oneTime,
            'monthly_total' => $monthly === [] ? null : $money($proposal->monthly_total),
            'one_time_total' => $oneTime === [] ? null : $money($proposal->one_time_total),
            'tax_note' => match ($profile->taxMode) {
                TaxMode::None => null,
                TaxMode::Gst => 'Amounts exclude GST, charged at the rate that applies when invoiced.',
                TaxMode::Simple => 'Amounts exclude '.$profile->taxLabel.', charged at the rate that applies when invoiced.',
            },
            'terms' => $proposal->terms,
        ];
    }
}
