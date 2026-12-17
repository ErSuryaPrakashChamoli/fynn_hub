<?php

namespace App\Support;

/**
 * The ad click and analytics identifiers that can come with a lead:
 * Google's gclid, gbraid and wbraid, Meta's fbclid and its fbc and fbp
 * cookies, and the GA4 client ID. Only well-formed values are kept, so
 * nothing else is ever passed on to an ad platform.
 */
final class ClickIdentifiers
{
    /**
     * Identifier => the form it must have.
     *
     * @var array<string, string>
     */
    public const array Patterns = [
        'gclid' => '/^[A-Za-z0-9_-]{10,255}$/',
        'gbraid' => '/^[A-Za-z0-9_-]{10,255}$/',
        'wbraid' => '/^[A-Za-z0-9_-]{10,255}$/',
        'fbclid' => '/^[A-Za-z0-9_-]{10,500}$/',
        'fbc' => '/^fb\.\d\.\d{10,13}\.[A-Za-z0-9_-]{10,500}$/',
        'fbp' => '/^fb\.\d\.\d{10,13}\.\d{1,20}$/',
        'ga_client_id' => '/^\d{1,20}\.\d{1,20}$/',
    ];

    /**
     * @var list<string>
     */
    public const array Keys = ['gclid', 'gbraid', 'wbraid', 'fbclid', 'fbc', 'fbp', 'ga_client_id'];

    /**
     * The identifiers ad platforms add to the landing page's address.
     *
     * @var list<string>
     */
    private const array UrlKeys = ['gclid', 'gbraid', 'wbraid', 'fbclid'];

    /**
     * Moves the identifiers out of an attribution array into its
     * `click_ids`. One the sender did not give is read from the landing
     * page's address when it is there.
     *
     * @param  array<string, mixed>  $attribution
     * @return array<string, mixed>
     */
    public static function extract(array $attribution): array
    {
        $found = [];

        foreach (self::Keys as $key) {
            $value = self::clean($key, $attribution[$key] ?? null);
            unset($attribution[$key]);

            if ($value !== null) {
                $found[$key] = $value;
            }
        }

        $found += self::fromUrl(is_string($attribution['page_url'] ?? null) ? $attribution['page_url'] : null);

        if ($found !== []) {
            $attribution['click_ids'] = $found;
        }

        return $attribution;
    }

    /**
     * The value when it has the identifier's form, otherwise null. A GA4
     * client ID may be given as the whole _ga cookie ("GA1.1.123.456").
     */
    public static function clean(string $key, mixed $value): ?string
    {
        if (! is_string($value) || ! isset(self::Patterns[$key])) {
            return null;
        }

        $value = trim($value);

        if ($key === 'ga_client_id' && preg_match('/^GA\d\.\d\.(\d{1,20}\.\d{1,20})$/', $value, $match) === 1) {
            $value = $match[1];
        }

        return preg_match(self::Patterns[$key], $value) === 1 ? $value : null;
    }

    /**
     * @return array<string, string>
     */
    public static function fromUrl(?string $url): array
    {
        $query = $url === null ? null : parse_url($url, PHP_URL_QUERY);

        if (! is_string($query) || $query === '') {
            return [];
        }

        parse_str($query, $parameters);
        $found = [];

        foreach (self::UrlKeys as $key) {
            $value = self::clean($key, $parameters[$key] ?? null);

            if ($value !== null) {
                $found[$key] = $value;
            }
        }

        return $found;
    }
}
