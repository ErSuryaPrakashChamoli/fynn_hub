<?php

use App\Enums\TaxMode;
use App\Services\Finance\InvoiceCalculator;

function calculateInvoice(TaxMode $mode, ?string $placeOfSupply, array $lines, string $label = 'Tax'): array
{
    return (new InvoiceCalculator)->calculate($mode, '27', $placeOfSupply, $label, array_map(fn (array $line): array => array_combine(['quantity', 'unit_price', 'tax_rate'], $line), $lines));
}

it('splits GST within the seller\'s state into equal CGST and SGST', function () {
    expect(calculateInvoice(TaxMode::Gst, '27', [[1, '40000', '18']]))->toBe([
        'lines' => [['amount' => 4_000_000, 'tax' => 720_000]],
        'subtotal' => 4_000_000,
        'tax' => 720_000,
        'total' => 4_720_000,
        'breakdown' => [
            ['label' => 'CGST', 'rate' => 9.0, 'amount' => 360_000],
            ['label' => 'SGST', 'rate' => 9.0, 'amount' => 360_000],
        ],
    ]);
});

it('charges IGST to another state or abroad', function (string $placeOfSupply) {
    expect(calculateInvoice(TaxMode::Gst, $placeOfSupply, [[1, '40000', '18']])['breakdown'])
        ->toBe([['label' => 'IGST', 'rate' => 18.0, 'amount' => 720_000]]);
})->with(['Karnataka' => '29', 'outside India' => '96']);

it('rounds each half of GST on its own, so CGST and SGST always match', function () {
    $within = calculateInvoice(TaxMode::Gst, '27', [[1, '10.03', '18']]);
    $across = calculateInvoice(TaxMode::Gst, '29', [[1, '10.03', '18']]);

    expect($within['tax'])->toBe(180)
        ->and(array_column($within['breakdown'], 'amount'))->toBe([90, 90])
        ->and($across['tax'])->toBe(181);
});

it('rounds amounts half up to the paisa and groups tax by rate, lowest first', function () {
    $result = calculateInvoice(TaxMode::Gst, '29', [[2.5, '1999.99', '18'], [1, '1000', '5'], [3, '100', '0']]);

    expect($result['lines'])->toBe([['amount' => 499_998, 'tax' => 90_000], ['amount' => 100_000, 'tax' => 5_000], ['amount' => 30_000, 'tax' => 0]])
        ->and($result['breakdown'])->toBe([
            ['label' => 'IGST', 'rate' => 5.0, 'amount' => 5_000],
            ['label' => 'IGST', 'rate' => 18.0, 'amount' => 90_000],
        ])
        ->and($result['total'])->toBe(724_998);
});

it('names a simple tax, and adds none when the organization charges no tax', function () {
    expect(calculateInvoice(TaxMode::Simple, null, [[1, '200', '5']], 'VAT')['breakdown'])->toBe([['label' => 'VAT', 'rate' => 5.0, 'amount' => 1_000]])
        ->and(calculateInvoice(TaxMode::None, null, [[1, '200', '18']]))->toMatchArray(['tax' => 0, 'total' => 20_000, 'breakdown' => []]);
});

it('refuses lines it cannot price', function (array $line, string $message) {
    expect(fn () => calculateInvoice(TaxMode::Gst, '27', [$line]))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no quantity' => [[0, '100', '18'], 'quantity above zero'],
    'a negative price' => [[1, '-5', '18'], 'price of zero or more'],
    'a rate above 100%' => [[1, '100', '100.5'], 'between 0 and 100%'],
    'text' => [[1, 'ten', '18'], 'must be numbers'],
    'an amount beyond the column' => [[99_999.99, '9999999999999', '0'], 'too large'],
    'a total beyond the column' => [[1, '999999999999.99', '18'], 'total is too large'],
]);

it('reads decimals exactly, without floating point', function (mixed $value, int $hundredths) {
    expect(InvoiceCalculator::hundredths($value))->toBe($hundredths);
})->with([
    ['0.29', 29],
    ['1999.99', 199_999],
    [18, 1_800],
    ['2.5', 250],
    ['40000.00', 4_000_000],
]);
