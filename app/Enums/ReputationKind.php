<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * A review (usually with a star rating) or a mention in a post, article
 * or comment.
 */
enum ReputationKind: string implements HasLabel
{
    case Review = 'review';
    case Mention = 'mention';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }
}
