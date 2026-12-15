<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What the website snippet reports. Form events carry the form's key, never
 * what was typed; an abandoned form carries the name of the last field used.
 */
enum WebsiteEventType: string implements HasLabel
{
    case PageView = 'page_view';
    case CtaClick = 'cta_click';
    case FormStart = 'form_start';
    case FormSubmit = 'form_submit';
    case FormAbandon = 'form_abandon';
    case ExperimentView = 'experiment_view';

    public function getLabel(): string
    {
        return match ($this) {
            self::PageView => 'Page view',
            self::CtaClick => 'Call-to-action click',
            self::FormStart => 'Form started',
            self::FormSubmit => 'Form submitted',
            self::FormAbandon => 'Form abandoned',
            self::ExperimentView => 'Experiment seen',
        };
    }

    /**
     * Events a funnel step or an experiment goal can be.
     *
     * @return list<self>
     */
    public static function goals(): array
    {
        return [self::PageView, self::CtaClick, self::FormStart, self::FormSubmit];
    }

    /**
     * What a goal's value is matched against, for forms.
     */
    public function valueLabel(): string
    {
        return match ($this) {
            self::PageView => 'Page path (end with * for a prefix)',
            self::CtaClick => 'Call-to-action label',
            default => 'Form key',
        };
    }
}
