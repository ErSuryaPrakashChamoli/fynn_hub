<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where people review or mention a client: review sites and app stores,
 * social or news sites where they talk about it, and listening tools that
 * collect mentions of tracked terms from many sites.
 */
enum ReputationPlatform: string implements HasLabel
{
    case Google = 'google';
    case Facebook = 'facebook';
    case Justdial = 'justdial';
    case Trustpilot = 'trustpilot';
    case PlayStore = 'play_store';
    case AppStore = 'app_store';
    case X = 'x';
    case Instagram = 'instagram';
    case YouTube = 'youtube';
    case LinkedIn = 'linkedin';
    case News = 'news';
    case Forum = 'forum';
    case Listening = 'listening';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Google => 'Google Business Profile',
            self::Facebook => 'Facebook',
            self::Justdial => 'Justdial',
            self::Trustpilot => 'Trustpilot',
            self::PlayStore => 'Google Play',
            self::AppStore => 'App Store',
            self::X => 'X',
            self::Instagram => 'Instagram',
            self::YouTube => 'YouTube',
            self::LinkedIn => 'LinkedIn',
            self::News => 'News site',
            self::Forum => 'Forum or community',
            self::Listening => 'Social listening tool',
            self::Other => 'Other',
        };
    }

    /**
     * What this platform mostly brings: rated reviews or mentions.
     */
    public function defaultKind(): ReputationKind
    {
        return match ($this) {
            self::Google, self::Facebook, self::Justdial, self::Trustpilot, self::PlayStore, self::AppStore => ReputationKind::Review,
            default => ReputationKind::Mention,
        };
    }
}
