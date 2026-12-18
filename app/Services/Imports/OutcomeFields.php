<?php

namespace App\Services\Imports;

use Illuminate\Support\Str;

/**
 * The columns of a sales outcome spreadsheet, with the header names
 * recognised automatically: how the lead is found (its reference, or the
 * customer's mobile number or email), and the progress to record.
 */
final class OutcomeFields
{
    /**
     * Field => [label, recognised headers].
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    public const array Fields = [
        'reference' => ['Lead reference (FH-…)', ['reference', 'lead reference', 'fli reference', 'fynnhub reference', 'lead ref', 'ref', 'reference number', 'lead id']],
        'mobile' => ['Mobile', ['mobile', 'mobile number', 'mobile no', 'phone', 'phone number', 'phone no', 'contact number', 'contact no']],
        'email' => ['Email', ['email', 'email address', 'e mail', 'email id']],
        'milestone' => ['Step reached', ['step', 'step reached', 'stage', 'milestone', 'status', 'lead status', 'progress']],
        'outcome' => ['Outcome', ['outcome', 'result', 'closure', 'closed reason', 'reason', 'lost reason']],
        'amount' => ['Approved or disbursed amount', ['amount', 'approved amount', 'disbursed amount', 'sanctioned amount']],
        'date' => ['Date', ['date', 'on', 'updated on', 'date of update', 'approval date', 'disbursal date', 'disbursement date']],
        'note' => ['Note', ['note', 'notes', 'remarks', 'comment', 'comments']],
    ];

    public static function label(string $field): string
    {
        return self::Fields[$field][0] ?? $field;
    }

    /**
     * Map each field to the first header that matches one of its names.
     * A header is used for one field at most.
     *
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    public static function guess(array $headers): array
    {
        $map = [];

        foreach (self::Fields as $field => [, $names]) {
            foreach ($headers as $header) {
                if (in_array(self::normalise($header), $names, true) && ! in_array($header, $map, true)) {
                    $map[$field] = $header;

                    break;
                }
            }
        }

        return $map;
    }

    private static function normalise(string $header): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower($header)));
    }
}
