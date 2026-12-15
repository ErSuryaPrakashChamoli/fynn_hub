<?php

namespace App\Services\Finance;

use App\Enums\TaxMode;
use App\Support\Finance\GstStates;
use InvalidArgumentException;

/**
 * Works out an invoice's line amounts, tax and totals in minor units
 * (paise, cents), rounding half up, never in floating point. Under GST a
 * line supplied within the seller's state is taxed half as CGST and half
 * as SGST, each rounded on its own so the two are always equal; any other
 * place of supply is taxed as IGST.
 */
class InvoiceCalculator
{
    /**
     * The most an amount column holds, in minor units.
     */
    public const MaxMinor = 99_999_999_999_999;

    /**
     * @param  list<array{quantity: mixed, unit_price: mixed, tax_rate: mixed}>  $lines
     * @return array{lines: list<array{amount: int, tax: int}>, subtotal: int, tax: int, total: int, breakdown: list<array{label: string, rate: float, amount: int}>}
     */
    public function calculate(TaxMode $mode, ?string $sellerState, ?string $placeOfSupply, string $taxLabel, array $lines): array
    {
        $intraState = $mode === TaxMode::Gst
            && GstStates::code($sellerState) !== null
            && GstStates::code($sellerState) === GstStates::code($placeOfSupply);
        $results = [];
        $byRate = [];

        foreach ($lines as $line) {
            $quantity = self::hundredths($line['quantity']);
            $unitPrice = self::hundredths($line['unit_price']);
            $rate = $mode === TaxMode::None ? 0 : self::hundredths($line['tax_rate']);

            if ($quantity <= 0 || $unitPrice < 0 || $rate < 0 || $rate > 10_000) {
                throw new InvalidArgumentException('Each line needs a quantity above zero, a price of zero or more and a tax rate between 0 and 100%.');
            }

            if ($unitPrice > intdiv(PHP_INT_MAX - 50, $quantity) || self::roundedDivision($quantity * $unitPrice, 100) > self::MaxMinor) {
                throw new InvalidArgumentException('A line amount is too large.');
            }

            $amount = self::roundedDivision($quantity * $unitPrice, 100);
            $tax = $intraState ? 2 * self::roundedDivision($amount * $rate, 20_000) : self::roundedDivision($amount * $rate, 10_000);

            $results[] = ['amount' => $amount, 'tax' => $tax];

            if ($tax > 0) {
                $byRate[$rate] = ($byRate[$rate] ?? 0) + $tax;
            }
        }

        ksort($byRate);
        $subtotal = array_sum(array_column($results, 'amount'));
        $taxTotal = array_sum(array_column($results, 'tax'));

        if ($subtotal + $taxTotal > self::MaxMinor) {
            throw new InvalidArgumentException('The invoice total is too large.');
        }

        return [
            'lines' => $results,
            'subtotal' => $subtotal,
            'tax' => $taxTotal,
            'total' => $subtotal + $taxTotal,
            'breakdown' => $this->breakdown($mode, $intraState, $taxLabel, $byRate),
        ];
    }

    /**
     * @param  array<int, int>  $byRate  rate in hundredths of a percent => tax in minor units
     * @return list<array{label: string, rate: float, amount: int}>
     */
    private function breakdown(TaxMode $mode, bool $intraState, string $taxLabel, array $byRate): array
    {
        $rows = [];

        foreach ($byRate as $rate => $tax) {
            if ($mode === TaxMode::Gst && $intraState) {
                $half = (float) ($rate / 200);
                $rows[] = ['label' => 'CGST', 'rate' => $half, 'amount' => intdiv($tax, 2)];
                $rows[] = ['label' => 'SGST', 'rate' => $half, 'amount' => intdiv($tax, 2)];
            } else {
                $rows[] = ['label' => $mode === TaxMode::Gst ? 'IGST' : $taxLabel, 'rate' => (float) ($rate / 100), 'amount' => $tax];
            }
        }

        return $rows;
    }

    /**
     * A decimal amount, quantity or rate in hundredths, exactly.
     */
    public static function hundredths(mixed $value): int
    {
        $text = trim((string) $value);

        if (preg_match('/^(-?)(\d+)(?:\.(\d{0,2})\d*)?$/', $text, $parts) !== 1) {
            throw new InvalidArgumentException('Amounts must be numbers.');
        }

        $hundredths = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');

        return $parts[1] === '-' ? -$hundredths : $hundredths;
    }

    /**
     * Half-up rounding of a non-negative division.
     */
    private static function roundedDivision(int $numerator, int $denominator): int
    {
        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }
}
