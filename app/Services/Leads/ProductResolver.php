<?php

namespace App\Services\Leads;

use App\Models\LoanProduct;
use App\Models\ProductAlias;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;

/**
 * Finds the FynnHub loan product for whatever a source sent: a code
 * ("personal_loan"), a website slug ("personal-loan"), a name ("Personal
 * Loan") or a configured alias ("PL").
 */
class ProductResolver
{
    /**
     * @var array<string, ?LoanProduct>
     */
    private array $resolved = [];

    public static function normalise(?string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', Str::lower(trim((string) $value))), '_');
    }

    public function resolve(?string $value): ?LoanProduct
    {
        $key = self::normalise($value);

        if ($key === '') {
            return null;
        }

        return $this->resolved[TenantContext::id().'|'.$key] ??= LoanProduct::query()->where('code', $key)->first()
            ?? ProductAlias::query()->where('alias', $key)->first()?->product
            ?? LoanProduct::query()->get()->first(fn (LoanProduct $product): bool => self::normalise($product->name) === $key);
    }
}
