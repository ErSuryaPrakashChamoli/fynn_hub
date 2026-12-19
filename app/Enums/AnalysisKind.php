<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What an analysis note is about.
 */
enum AnalysisKind: string implements HasLabel
{
    case Seo = 'seo';
    case Ads = 'ads';
    case Posts = 'posts';
    case Leads = 'leads';

    public function getLabel(): string
    {
        return match ($this) {
            self::Seo => 'SEO suggestions',
            self::Ads => 'Paid campaigns',
            self::Posts => 'Social posts',
            self::Leads => 'Leads',
        };
    }

    /**
     * The AI purpose its drafts are recorded under.
     */
    public function purpose(): string
    {
        return 'analysis.'.$this->value;
    }
}
