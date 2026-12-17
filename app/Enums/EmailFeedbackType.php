<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What a mail system reports about an email after it was sent.
 */
enum EmailFeedbackType: string implements HasColor, HasLabel
{
    case HardBounce = 'hard_bounce';
    case SoftBounce = 'soft_bounce';
    case Complaint = 'complaint';

    public function getLabel(): string
    {
        return match ($this) {
            self::HardBounce => 'Bounced (address does not exist)',
            self::SoftBounce => 'Bounced for now (mailbox full or server busy)',
            self::Complaint => 'Marked as spam',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::HardBounce, self::Complaint => 'danger',
            self::SoftBounce => 'warning',
        };
    }

    /**
     * The type a provider's export names, as "bounce", "Permanent",
     * "transient", "spamreport" or "complaint".
     */
    public static function fromProviderName(string $name): ?self
    {
        $name = str_replace([' ', '-'], '_', mb_strtolower(trim($name)));

        return match ($name) {
            'hard_bounce', 'hard', 'bounce', 'bounced', 'permanent', 'permanent_bounce', 'hardbounce', 'invalid', 'blocked_invalid' => self::HardBounce,
            'soft_bounce', 'soft', 'transient', 'transient_bounce', 'softbounce', 'deferred' => self::SoftBounce,
            'complaint', 'complained', 'spam', 'spam_report', 'spamreport', 'spam_complaint', 'abuse' => self::Complaint,
            default => null,
        };
    }
}
