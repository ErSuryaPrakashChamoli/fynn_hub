<?php

namespace App\Support\Security;

/**
 * Decides whether FynnHub may call a URL that an organization entered for
 * its own LMS or website. Outside local development, the URL must use
 * HTTPS and must not reach loopback, private, link-local or reserved
 * addresses (the cloud metadata service, the database, other internal
 * services), so one tenant cannot use FynnHub to probe the platform's
 * network. Checked when the URL is saved and again before every call,
 * because DNS can change in between.
 */
class OutboundUrlGuard
{
    /**
     * Why the URL may not be called, or null when it may.
     */
    public static function problem(?string $url): ?string
    {
        if (blank($url)) {
            return 'The URL is missing.';
        }

        $parts = parse_url((string) $url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'The URL must start with https:// and name a host.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The URL must not contain a user name or password.';
        }

        if (config('fynnhub.integrations.allow_private_hosts')) {
            return null;
        }

        if ($scheme !== 'https') {
            return 'The URL must use HTTPS.';
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return 'The URL must point to a public host.';
        }

        foreach (self::addresses($host) as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return 'The URL must point to a public address, not '.$address.'.';
            }
        }

        return null;
    }

    public static function allows(?string $url): bool
    {
        return self::problem($url) === null;
    }

    /**
     * The IP addresses a host resolves to (the host itself when it is an IP).
     *
     * @return list<string>
     */
    private static function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null,
            $records,
        )));
    }
}
