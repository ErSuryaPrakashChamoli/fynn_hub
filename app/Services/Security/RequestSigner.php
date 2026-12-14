<?php

namespace App\Services\Security;

/**
 * The FynnEdge request-signing scheme, shared by the website, FynnHub and
 * the LMS:
 *
 *   X-FynnEdge-Timestamp: <unix seconds>
 *   X-FynnEdge-Signature: sha256=<hex HMAC-SHA256(secret, signing string)>
 *
 * The signing string is "<timestamp>.<raw body>" for requests with a body
 * (exactly what the website's FynnOn module signs), and
 * "<timestamp>.<METHOD> <path and query>" for requests without one (GET).
 */
final class RequestSigner
{
    public const string TimestampHeader = 'X-FynnEdge-Timestamp';

    public const string SignatureHeader = 'X-FynnEdge-Signature';

    public static function signingString(string $timestamp, string $method, string $pathWithQuery, string $body): string
    {
        return $body === ''
            ? $timestamp.'.'.strtoupper($method).' '.$pathWithQuery
            : $timestamp.'.'.$body;
    }

    public static function signature(string $secret, string $signingString): string
    {
        return 'sha256='.hash_hmac('sha256', $signingString, $secret);
    }

    /**
     * @return array{X-FynnEdge-Timestamp: string, X-FynnEdge-Signature: string}
     */
    public static function headers(string $secret, string $method, string $pathWithQuery, string $body, ?int $timestamp = null): array
    {
        $timestamp = (string) ($timestamp ?? now()->getTimestamp());

        return [
            self::TimestampHeader => $timestamp,
            self::SignatureHeader => self::signature($secret, self::signingString($timestamp, $method, $pathWithQuery, $body)),
        ];
    }

    public static function isFresh(?string $timestamp, ?int $toleranceSeconds = null): bool
    {
        if ($timestamp === null || ! ctype_digit($timestamp)) {
            return false;
        }

        $tolerance = $toleranceSeconds ?? (int) config('fynnhub.api.signature_tolerance_seconds');

        return abs(now()->getTimestamp() - (int) $timestamp) <= $tolerance;
    }
}
