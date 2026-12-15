<?php

namespace App\Services\Finance;

use App\Enums\TaxMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Invoice numbers: prefix, period and a running number, such as
 * "FE/26-27/0001". Under GST the period is the Indian financial year
 * (April to March) and the number stays within GST's 16 characters for a
 * prefix of up to five; otherwise it is the calendar year. Numbers are
 * taken under a row lock, so they never repeat or skip; call within a
 * transaction. The series row is locked before anything else, so issuing
 * invoices at the same time queues for it instead of deadlocking (DEF-21);
 * it is created only for the first number of a series.
 */
class InvoiceNumbering
{
    public function next(int $organizationId, string $prefix, string $period): string
    {
        $series = ltrim($prefix.'/'.$period, '/');

        $sequence = $this->lockedSequence($organizationId, $series);

        if ($sequence === null) {
            DB::table('invoice_sequences')->insertOrIgnore([
                'organization_id' => $organizationId,
                'series' => $series,
                'next_number' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $sequence = $this->lockedSequence($organizationId, $series);
        }

        DB::table('invoice_sequences')->where('id', $sequence->id)->update(['next_number' => $sequence->next_number + 1, 'updated_at' => now()]);

        return $series.'/'.str_pad((string) $sequence->next_number, 4, '0', STR_PAD_LEFT);
    }

    private function lockedSequence(int $organizationId, string $series): ?object
    {
        return DB::table('invoice_sequences')
            ->where('organization_id', $organizationId)
            ->where('series', $series)
            ->lockForUpdate()
            ->first();
    }

    /**
     * The numbering period an issue date falls in.
     */
    public function period(CarbonInterface $issueDate, TaxMode $mode): string
    {
        if ($mode !== TaxMode::Gst) {
            return $issueDate->format('Y');
        }

        $startYear = $issueDate->month >= 4 ? $issueDate->year : $issueDate->year - 1;

        return sprintf('%02d-%02d', $startYear % 100, ($startYear + 1) % 100);
    }
}
