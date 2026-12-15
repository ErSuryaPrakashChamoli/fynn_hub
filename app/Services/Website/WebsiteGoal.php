<?php

namespace App\Services\Website;

use App\Enums\WebsiteEventType;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Something a visitor does that a funnel step or an experiment goal looks
 * for: an event, optionally with a value. For page views the value is a
 * path ("/apply", or "/loans/*" for every page under /loans/); for clicks
 * the call-to-action label; for forms the form key. Labels and form keys
 * are compared without regard to case.
 */
final readonly class WebsiteGoal
{
    public function __construct(public WebsiteEventType $event, public ?string $value = null) {}

    /**
     * @param  array<string, mixed>  $definition  {event, value?}
     */
    public static function fromArray(array $definition): self
    {
        $event = $definition['event'] ?? null;
        $value = trim((string) ($definition['value'] ?? ''));

        return new self($event instanceof WebsiteEventType ? $event : WebsiteEventType::from((string) $event), $value === '' ? null : $value);
    }

    /**
     * @param  array{event: string|WebsiteEventType, path?: ?string, label?: ?string, form_key?: ?string}  $event
     */
    public function matches(array $event): bool
    {
        $type = $event['event'] instanceof WebsiteEventType ? $event['event'] : WebsiteEventType::tryFrom((string) $event['event']);

        if ($type !== $this->event) {
            return false;
        }

        if ($this->value === null) {
            return true;
        }

        return match ($this->event) {
            WebsiteEventType::PageView => $this->pathMatches((string) ($event['path'] ?? '')),
            WebsiteEventType::CtaClick => mb_strtolower((string) ($event['label'] ?? '')) === mb_strtolower($this->value),
            default => (string) ($event['form_key'] ?? '') === mb_strtolower($this->value),
        };
    }

    /**
     * Limit a query on website_events to this goal.
     */
    public function constrain(Builder $query, string $table = 'website_events'): Builder
    {
        $query->where("{$table}.event", $this->event->value);

        if ($this->value === null) {
            return $query;
        }

        return match ($this->event) {
            WebsiteEventType::PageView => str_ends_with($this->value, '*')
                ? $query->whereRaw("substr({$table}.path, 1, ?) = ?", [mb_strlen(rtrim($this->value, '*')), rtrim($this->value, '*')])
                : $query->whereIn("{$table}.path", array_values(array_unique([$this->value, rtrim($this->value, '/') ?: '/', rtrim($this->value, '/').'/']))),
            WebsiteEventType::CtaClick => $query->whereRaw("lower({$table}.label) = ?", [mb_strtolower($this->value)]),
            default => $query->where("{$table}.form_key", mb_strtolower($this->value)),
        };
    }

    public function describe(): string
    {
        return $this->event->getLabel().($this->value === null ? '' : ': '.$this->value);
    }

    private function pathMatches(string $path): bool
    {
        if (str_ends_with((string) $this->value, '*')) {
            return str_starts_with($path, rtrim((string) $this->value, '*'));
        }

        return (rtrim($path, '/') ?: '/') === (rtrim((string) $this->value, '/') ?: '/');
    }
}
