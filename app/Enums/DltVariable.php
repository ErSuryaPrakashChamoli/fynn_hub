<?php

namespace App\Enums;

/**
 * The tags a variable in a DLT content template must carry, from TRAI's
 * direction of 18 November 2025 (Annexure I), and what each may hold.
 * Untagged {#var#} variables are no longer accepted by the operators.
 */
enum DltVariable: string
{
    case Numeric = 'numeric';
    case Url = 'url';
    case AppLink = 'urlott';
    case CallbackNumber = 'cbn';
    case Email = 'email';
    case Alphanumeric = 'alphanumeric';

    public const int AlphanumericMaxLength = 40;

    /**
     * The tag as written in a template, without braces: "numeric" or its
     * alias "number".
     */
    public static function fromTag(string $tag): ?self
    {
        $tag = mb_strtolower($tag);

        return $tag === 'number' ? self::Numeric : self::tryFrom($tag);
    }

    /**
     * The text the variable may hold, as a regular expression without
     * delimiters.
     */
    public function pattern(): string
    {
        return match ($this) {
            self::Numeric => '[0-9]+',
            self::Url, self::AppLink => '\S+',
            self::CallbackNumber => '\+?[0-9]{5,15}',
            self::Email => '[^\s@]+@[^\s@]+',
            self::Alphanumeric => '[^\r\n]{0,'.self::AlphanumericMaxLength.'}',
        };
    }

    public function describe(): string
    {
        return match ($this) {
            self::Numeric => 'a number',
            self::Url => 'a registered web link',
            self::AppLink => 'a registered app link',
            self::CallbackNumber => 'a registered call-back number',
            self::Email => 'an email address',
            self::Alphanumeric => 'text of up to '.self::AlphanumericMaxLength.' characters',
        };
    }
}
