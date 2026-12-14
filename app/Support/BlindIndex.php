<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Keyed HMAC "blind indexes" for encrypted personal data, so a mobile number
 * or email can be looked up and deduplicated without storing it in clear.
 */
class BlindIndex
{
    public function __construct(private ?string $key = null) {}

    public function mobile(?string $normalisedMobile): ?string
    {
        return $this->hash('mobile', $normalisedMobile);
    }

    public function email(?string $email): ?string
    {
        return $this->hash('email', $email === null ? null : Str::lower(trim($email)));
    }

    private function hash(string $type, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return hash_hmac('sha256', $type.':'.$value, $this->key());
    }

    private function key(): string
    {
        $key = $this->key ?? config('fynnhub.blind_index_key') ?: config('app.key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('No blind index key: set FYNNHUB_BLIND_INDEX_KEY or APP_KEY.');
        }

        return str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key;
    }
}
