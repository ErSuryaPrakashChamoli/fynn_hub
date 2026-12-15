<?php

namespace App\Services\Leads;

use Illuminate\Support\Facades\DB;

/**
 * Issues readable lead references such as FH-26-000123: prefix, two-digit
 * year and a six-digit sequence that restarts every year. The sequence row is
 * locked, so concurrent intake never issues the same number twice; it is
 * locked before anything else and created only for a new year, so
 * concurrent intake queues for it instead of deadlocking (DEF-21).
 */
class ReferenceGenerator
{
    public function next(): string
    {
        $year = (int) now()->format('Y');

        $value = DB::transaction(function () use ($year): int {
            $current = DB::table('reference_sequences')->where('year', $year)->lockForUpdate()->value('last_value');

            if ($current === null) {
                DB::table('reference_sequences')->insertOrIgnore([
                    'year' => $year,
                    'last_value' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $current = DB::table('reference_sequences')->where('year', $year)->lockForUpdate()->value('last_value');
            }

            $current = (int) $current;

            DB::table('reference_sequences')->where('year', $year)->update([
                'last_value' => $current + 1,
                'updated_at' => now(),
            ]);

            return $current + 1;
        });

        return sprintf('%s-%s-%06d', config('fynnhub.reference_prefix'), substr((string) $year, -2), $value);
    }
}
