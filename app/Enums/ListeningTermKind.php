<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a tracked term is, told by how it is written: a hashtag (#acme), an
 * account handle (@acme) or words (Acme Home Loans).
 */
enum ListeningTermKind: string implements HasLabel
{
    case Hashtag = 'hashtag';
    case Handle = 'handle';
    case Keyword = 'keyword';

    public function getLabel(): string
    {
        return match ($this) {
            self::Hashtag => 'Hashtag',
            self::Handle => 'Handle',
            self::Keyword => 'Words',
        };
    }

    public static function of(string $term): self
    {
        return match (mb_substr(trim($term), 0, 1)) {
            '#' => self::Hashtag,
            '@' => self::Handle,
            default => self::Keyword,
        };
    }

    /**
     * Whether the term is written as this kind needs: a hashtag of letters,
     * numbers and underscores; a handle that may also have dots inside it;
     * words with at least two letters or numbers.
     */
    public function isWellFormed(string $term): bool
    {
        return match ($this) {
            self::Hashtag => preg_match('/^#[\p{L}\p{M}\p{N}_]{1,99}$/u', $term) === 1,
            self::Handle => preg_match('/^@[\p{L}\p{M}\p{N}_](?:[\p{L}\p{M}\p{N}_.]{0,97}[\p{L}\p{M}\p{N}_])?$/u', $term) === 1,
            self::Keyword => mb_strlen($term) <= 100 && preg_match_all('/[\p{L}\p{N}]/u', $term) >= 2,
        };
    }

    /**
     * A case-insensitive pattern finding the term as a whole: "#acme" not
     * inside "#acmeloans", "@acme" not inside "@acme.official" (but before
     * a full stop), words not inside longer words, across any spacing.
     */
    public function pattern(string $term): string
    {
        $word = '[\p{L}\p{M}\p{N}_]';

        return match ($this) {
            self::Hashtag => '/(?<![\p{L}\p{M}\p{N}_#])'.preg_quote($term, '/').'(?!'.$word.')/iu',
            self::Handle => '/(?<![\p{L}\p{M}\p{N}_@.])'.preg_quote($term, '/').'(?!'.$word.'|\.'.$word.')/iu',
            self::Keyword => '/(?<!'.$word.')'.implode('\s+', array_map(fn (string $part): string => preg_quote($part, '/'), preg_split('/\s+/u', $term) ?: [])).'(?!'.$word.')/iu',
        };
    }
}
