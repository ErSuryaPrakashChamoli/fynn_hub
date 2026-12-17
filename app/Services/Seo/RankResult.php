<?php

namespace App\Services\Seo;

use Carbon\CarbonImmutable;

/**
 * What became of a keyword check sent to the rank-check provider.
 */
final readonly class RankResult
{
    /**
     * @param  list<array{domain: string, url: ?string, position: int}>  $organic  the organic results, best first
     */
    private function __construct(
        public bool $ready,
        public bool $waiting,
        public array $organic = [],
        public ?CarbonImmutable $checkedAt = null,
        public ?string $error = null,
    ) {}

    /**
     * @param  list<array{domain: string, url: ?string, position: int}>  $organic
     */
    public static function ready(array $organic, ?CarbonImmutable $checkedAt): self
    {
        return new self(ready: true, waiting: false, organic: $organic, checkedAt: $checkedAt);
    }

    public static function waiting(): self
    {
        return new self(ready: false, waiting: true);
    }

    public static function failed(string $error): self
    {
        return new self(ready: false, waiting: false, error: $error);
    }

    /**
     * The best organic position of a domain and its page, or null when it
     * is not in the results. Its subdomains ("www." among them) count as
     * the domain.
     *
     * @return array{position: int, url: ?string}|null
     */
    public function positionOf(string $domain): ?array
    {
        $domain = mb_strtolower($domain);

        foreach ($this->organic as $result) {
            $found = mb_strtolower($result['domain']);

            if ($found === $domain || str_ends_with($found, '.'.$domain)) {
                return ['position' => $result['position'], 'url' => $result['url']];
            }
        }

        return null;
    }
}
