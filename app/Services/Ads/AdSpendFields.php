<?php

namespace App\Services\Ads;

use Illuminate\Support\Str;

/**
 * The figures a spend export's columns can be mapped to, with the header
 * names Meta Ads Manager, Google Ads, LinkedIn Campaign Manager and
 * Microsoft Advertising use for them. Ad set and ad columns are optional:
 * an export by ad set or ad keeps that detail.
 */
final class AdSpendFields
{
    /**
     * Field => [label, recognised headers, recognised header prefixes].
     *
     * @var array<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    public const array Fields = [
        'date' => ['Day', ['day', 'date', 'reporting starts', 'start date', 'start date in utc', 'date start', 'time period', 'gregorian date'], []],
        'campaign_id' => ['Campaign ID', ['campaign id', 'campaignid'], []],
        'campaign_name' => ['Campaign name', ['campaign name', 'campaign'], []],
        'adset_id' => ['Ad set ID', ['ad set id', 'adset id', 'ad group id', 'adgroupid'], []],
        'adset_name' => ['Ad set name', ['ad set name', 'adset name', 'ad set', 'ad group', 'ad group name'], []],
        'ad_id' => ['Ad ID', ['ad id', 'adid'], []],
        'ad_name' => ['Ad name', ['ad name', 'ad'], []],
        'spend' => ['Spend', ['spend', 'cost', 'amount spent', 'total spent', 'spent'], ['amount spent', 'cost ', 'spend ', 'total spent']],
        'impressions' => ['Impressions', ['impressions', 'impr'], []],
        'clicks' => ['Clicks', ['clicks', 'link clicks', 'clicks all'], []],
        'leads' => ['Leads reported by the platform', ['leads', 'results', 'conversions', 'all conv', 'on facebook leads'], []],
        'currency' => ['Currency', ['currency', 'currency code'], []],
    ];

    public static function label(string $field): string
    {
        return self::Fields[$field][0] ?? $field;
    }

    /**
     * Map each field to the first matching header, by exact name and then
     * by prefix ("Amount spent (INR)"). A header is used once at most.
     *
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    public static function guess(array $headers): array
    {
        $normalised = array_combine($headers, array_map(self::normalise(...), $headers));
        $map = [];

        foreach (self::Fields as $field => [, $names, $prefixes]) {
            foreach ($normalised as $header => $key) {
                if (in_array($key, $names, true) && ! in_array($header, $map, true)) {
                    $map[$field] = $header;

                    continue 2;
                }
            }

            foreach ($normalised as $header => $key) {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($key.' ', $prefix) && ! in_array($header, $map, true)) {
                        $map[$field] = $header;

                        continue 3;
                    }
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
