<?php

namespace App\Services\Website;

use App\Enums\ExperimentStatus;
use App\Enums\Feature;
use App\Enums\WebsiteEventType;
use App\Models\Website;
use App\Models\WebsiteEvent;
use App\Models\WebsiteExperiment;
use App\Models\WebsiteExperimentExposure;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Stores what the website snippet reports. A batch is accepted only for an
 * active site, from one of its own origins, of an active organization whose
 * plan includes website analytics. Each event is checked on its own:
 * malformed ones are dropped, the rest stored. Bots are ignored. Only paths
 * are kept (never query strings, which can hold personal data), only the
 * host of a referrer, and no IP address. Events of a batch get the time
 * they arrived, a microsecond apart in the order sent, so a conversion is
 * counted only when it came after the visitor first saw an experiment.
 */
class WebsiteEventCollector
{
    public const int MaxEventsPerBatch = 20;

    private const string BotPattern = '/bot|crawl|spider|slurp|headless|lighthouse|pagespeed|preview|monitor|curl|wget|python|scrapy|httpclient/i';

    private const string IdPattern = '/^[A-Za-z0-9_-]{8,40}$/';

    public function __construct(private Entitlements $entitlements) {}

    /**
     * @param  array<string, mixed>  $payload  {site: string, events: list<array<string, mixed>>}
     * @return int events stored
     *
     * @throws ValidationException when the batch is malformed
     * @throws AuthorizationException when the site may not report events
     */
    public function collect(array $payload, ?string $origin, ?string $userAgent): int
    {
        $events = $payload['events'] ?? null;

        if (! is_string($payload['site'] ?? null) || ! is_array($events) || ! array_is_list($events) || $events === [] || count($events) > self::MaxEventsPerBatch) {
            throw ValidationException::withMessages(['events' => 'Send a site key and 1 to '.self::MaxEventsPerBatch.' events.']);
        }

        $website = Website::query()->withoutGlobalScopes()->with('organization')->where('site_key', $payload['site'])->first();

        if ($website === null || ! $website->is_active || ! $website->organization?->isActive() || ! $website->allowsOrigin($origin)
            || ! $this->entitlements->allows(Feature::WebsiteAnalytics, $website->organization)) {
            throw new AuthorizationException('This site may not report events.');
        }

        if (preg_match(self::BotPattern, (string) $userAgent) === 1) {
            return 0;
        }

        return TenantContext::run($website->organization_id, fn (): int => $this->store($website, $events, $this->device((string) $userAgent)));
    }

    /**
     * @param  list<mixed>  $events
     */
    private function store(Website $website, array $events, string $device): int
    {
        $experiments = $website->experiments()->where('status', ExperimentStatus::Running)->get()->keyBy('key');
        $now = now();
        $rows = [];
        $exposures = [];

        foreach ($events as $event) {
            $row = is_array($event) ? $this->row($website, $event, $experiments) : null;

            if ($row === null) {
                continue;
            }

            $at = $now->copy()->addMicroseconds(count($rows))->format('Y-m-d H:i:s.u');
            $rows[] = [...$row, 'organization_id' => $website->organization_id, 'website_id' => $website->getKey(), 'occurred_at' => $at, 'device' => $device];

            if ($row['event'] === WebsiteEventType::ExperimentView->value) {
                $exposures[] = [
                    'organization_id' => $website->organization_id,
                    'website_experiment_id' => $experiments[$row['experiment_key']]->getKey(),
                    'visitor_id' => $row['visitor_id'],
                    'variant_key' => $row['variant_key'],
                    'first_seen_at' => $at,
                ];
            }
        }

        if ($rows !== []) {
            WebsiteEvent::query()->insert($rows);
            WebsiteExperimentExposure::query()->insertOrIgnore($exposures);
            Website::query()->whereKey($website->getKey())
                ->where(fn ($query) => $query->whereNull('last_event_at')->orWhere('last_event_at', '<', $now->copy()->subMinutes(5)))
                ->update(['last_event_at' => $now]);
        }

        return count($rows);
    }

    /**
     * A storable event, or null when it is malformed.
     *
     * @param  array<mixed>  $event
     * @param  Collection<string, WebsiteExperiment>  $experiments
     * @return array<string, ?string>|null
     */
    private function row(Website $website, array $event, Collection $experiments): ?array
    {
        $type = WebsiteEventType::tryFrom((string) ($event['type'] ?? ''));
        $visitor = (string) ($event['visitor'] ?? '');
        $session = (string) ($event['session'] ?? '');
        $path = $this->path($event['path'] ?? null);

        if ($type === null || preg_match(self::IdPattern, $visitor) !== 1 || preg_match(self::IdPattern, $session) !== 1 || $path === null) {
            return null;
        }

        $formKey = $this->text($event['form'] ?? null, 100, '/^[A-Za-z0-9 _.:\/-]+$/');
        $formKey = $formKey === null ? null : mb_strtolower($formKey);
        $label = $this->text($event['label'] ?? null, 150);
        $experimentKey = $this->text($event['experiment'] ?? null, 64);
        $variantKey = $this->text($event['variant'] ?? null, 32);

        $valid = match ($type) {
            WebsiteEventType::CtaClick => $label !== null,
            WebsiteEventType::FormStart, WebsiteEventType::FormSubmit, WebsiteEventType::FormAbandon => $formKey !== null,
            WebsiteEventType::ExperimentView => $experimentKey !== null && isset($experiments[$experimentKey]) && in_array($variantKey, $experiments[$experimentKey]->variantKeys(), true),
            WebsiteEventType::PageView => true,
        };

        if (! $valid) {
            return null;
        }

        $utm = (array) ($event['utm'] ?? []);
        $isPageView = $type === WebsiteEventType::PageView;

        return [
            'event' => $type->value,
            'visitor_id' => $visitor,
            'session_id' => $session,
            'path' => $path,
            'form_key' => in_array($type, [WebsiteEventType::FormStart, WebsiteEventType::FormSubmit, WebsiteEventType::FormAbandon], true) ? $formKey : null,
            'label' => in_array($type, [WebsiteEventType::CtaClick, WebsiteEventType::FormAbandon], true) ? $label : null,
            'utm_source' => $isPageView ? $this->text($utm['source'] ?? null, 150) : null,
            'utm_medium' => $isPageView ? $this->text($utm['medium'] ?? null, 150) : null,
            'utm_campaign' => $isPageView ? $this->text($utm['campaign'] ?? null, 150) : null,
            'utm_content' => $isPageView ? $this->text($utm['content'] ?? null, 150) : null,
            'utm_term' => $isPageView ? $this->text($utm['term'] ?? null, 150) : null,
            'referrer_host' => $isPageView ? $this->referrerHost($website, $event['referrer'] ?? null) : null,
            'experiment_key' => $type === WebsiteEventType::ExperimentView ? $experimentKey : null,
            'variant_key' => $type === WebsiteEventType::ExperimentView ? $variantKey : null,
        ];
    }

    /**
     * The path alone: no query string or fragment.
     */
    private function path(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $path = (string) preg_replace('/[?#].*$/s', '', trim($value));

        return str_starts_with($path, '/') && ! str_starts_with($path, '//') ? mb_substr($path, 0, 500) : null;
    }

    private function text(mixed $value, int $limit, ?string $pattern = null): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value));

        if ($text === '' || ($pattern !== null && preg_match($pattern, $text) !== 1)) {
            return null;
        }

        return mb_substr($text, 0, $limit);
    }

    /**
     * The referring site's host, or null when the visitor came from the
     * site itself or the referrer is not a web address.
     */
    private function referrerHost(Website $website, mixed $referrer): ?string
    {
        $host = is_string($referrer) ? mb_strtolower((string) parse_url($referrer, PHP_URL_HOST)) : '';

        if ($host === '' || ! in_array(parse_url((string) $referrer, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        $host = (string) preg_replace('/^www\./', '', $host);

        return $host === $website->domain || str_ends_with($host, '.'.$website->domain) ? null : mb_substr($host, 0, 253);
    }

    private function device(string $userAgent): string
    {
        return match (true) {
            preg_match('/ipad|tablet|kindle|silk|(android(?!.*mobile))/i', $userAgent) === 1 => WebsiteEvent::DeviceTablet,
            preg_match('/mobi|iphone|ipod|android.*mobile|windows phone/i', $userAgent) === 1 => WebsiteEvent::DeviceMobile,
            default => WebsiteEvent::DeviceDesktop,
        };
    }
}
