<?php

namespace App\Support\Finance;

/**
 * GST state and union territory codes, for the place of supply. "96"
 * stands for a client outside India.
 */
final class GstStates
{
    public const OutsideIndia = '96';

    private const States = [
        '01' => 'Jammu and Kashmir',
        '02' => 'Himachal Pradesh',
        '03' => 'Punjab',
        '04' => 'Chandigarh',
        '05' => 'Uttarakhand',
        '06' => 'Haryana',
        '07' => 'Delhi',
        '08' => 'Rajasthan',
        '09' => 'Uttar Pradesh',
        '10' => 'Bihar',
        '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh',
        '13' => 'Nagaland',
        '14' => 'Manipur',
        '15' => 'Mizoram',
        '16' => 'Tripura',
        '17' => 'Meghalaya',
        '18' => 'Assam',
        '19' => 'West Bengal',
        '20' => 'Jharkhand',
        '21' => 'Odisha',
        '22' => 'Chhattisgarh',
        '23' => 'Madhya Pradesh',
        '24' => 'Gujarat',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu',
        '27' => 'Maharashtra',
        '29' => 'Karnataka',
        '30' => 'Goa',
        '31' => 'Lakshadweep',
        '32' => 'Kerala',
        '33' => 'Tamil Nadu',
        '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands',
        '36' => 'Telangana',
        '37' => 'Andhra Pradesh',
        '38' => 'Ladakh',
        '97' => 'Other territory',
        self::OutsideIndia => 'Outside India',
    ];

    /**
     * @return array<string, string> code => "code – name"
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::States as $code => $name) {
            $options[self::pad($code)] = self::pad($code).' – '.$name;
        }

        return $options;
    }

    /**
     * A known code as its two characters ("7" and 7 become "07"), or null.
     * PHP turns array keys such as "27" into integers, so codes read back
     * from forms and settings go through here.
     */
    public static function code(mixed $value): ?string
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $code = self::pad($value);

        return array_key_exists($code, self::States) ? $code : null;
    }

    public static function exists(mixed $code): bool
    {
        return self::code($code) !== null;
    }

    public static function name(mixed $code): ?string
    {
        $code = self::code($code);

        return $code === null ? null : self::States[$code];
    }

    private static function pad(int|string $code): string
    {
        return str_pad(trim((string) $code), 2, '0', STR_PAD_LEFT);
    }
}
