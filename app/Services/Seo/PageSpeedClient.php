<?php

namespace App\Services\Seo;

use App\Enums\PageSpeedStrategy;
use App\Support\Security\OutboundUrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Asks Google PageSpeed Insights (API v5) to test a public page for
 * performance. Returns the Lighthouse lab figures and, when the Chrome UX
 * Report has enough visits, the Core Web Vitals of real visitors: for the
 * page, or for the whole site when Google falls back to the origin. The
 * API key travels only in the request; nothing stores it.
 */
class PageSpeedClient
{
    /**
     * Lab audit => figure.
     *
     * @var array<string, string>
     */
    private const array LabAudits = [
        'largest-contentful-paint' => 'lab_lcp_ms',
        'cumulative-layout-shift' => 'lab_cls',
        'total-blocking-time' => 'lab_tbt_ms',
        'first-contentful-paint' => 'lab_fcp_ms',
        'speed-index' => 'lab_speed_index_ms',
    ];

    /**
     * @return array{ok: true, figures: array<string, mixed>, checked_at: ?string}|array{ok: false, error: string}
     */
    public function run(string $url, PageSpeedStrategy $strategy): array
    {
        if (($problem = OutboundUrlGuard::problem($url)) !== null) {
            return ['ok' => false, 'error' => $problem];
        }

        $key = config('fynnhub.seo.pagespeed_key');

        try {
            $response = Http::timeout((int) config('fynnhub.seo.pagespeed_timeout_seconds'))
                ->connectTimeout(10)
                ->acceptJson()
                ->get((string) config('fynnhub.seo.pagespeed_url'), array_filter([
                    'url' => $url,
                    'strategy' => $strategy->value,
                    'category' => 'performance',
                    'key' => filled($key) ? (string) $key : null,
                ]));
        } catch (ConnectionException $exception) {
            return ['ok' => false, 'error' => 'Could not reach Google PageSpeed Insights: '.Str::limit(self::redact($exception->getMessage()), 200)];
        }

        $json = $response->json();

        if (! $response->successful() || ! is_array($json) || ! is_array($json['lighthouseResult'] ?? null)) {
            return ['ok' => false, 'error' => $this->problem($response->status(), is_array($json) ? $json : [], filled($key))];
        }

        return ['ok' => true, 'figures' => $this->figures($json), 'checked_at' => is_string($json['analysisUTCTimestamp'] ?? null) ? $json['analysisUTCTimestamp'] : null];
    }

    /**
     * An error message without the request address or the API key, which
     * HTTP client errors quote.
     */
    public static function redact(string $message): string
    {
        $key = (string) config('fynnhub.seo.pagespeed_key');
        $message = (string) preg_replace('~\s*\bfor\s+https?://\S+~i', '', $message);

        return $key === '' ? $message : str_replace([$key, rawurlencode($key)], 'REDACTED', $message);
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function figures(array $json): array
    {
        $lighthouse = $json['lighthouseResult'];
        $score = data_get($lighthouse, 'categories.performance.score');
        $figures = ['performance_score' => is_numeric($score) ? (int) round((float) $score * 100) : null];

        foreach (self::LabAudits as $audit => $figure) {
            $value = data_get($lighthouse, "audits.{$audit}.numericValue");
            $figures[$figure] = ! is_numeric($value) ? null : ($figure === 'lab_cls' ? round((float) $value, 3) : (int) round((float) $value));
        }

        $field = is_array($json['loadingExperience'] ?? null) && ($json['loadingExperience']['metrics'] ?? []) !== [] ? $json['loadingExperience'] : null;
        $field ??= is_array($json['originLoadingExperience'] ?? null) && ($json['originLoadingExperience']['metrics'] ?? []) !== [] ? [...$json['originLoadingExperience'], 'origin_fallback' => true] : null;
        $percentile = fn (string $metric): ?float => is_numeric(data_get($field, "metrics.{$metric}.percentile")) ? (float) data_get($field, "metrics.{$metric}.percentile") : null;

        return [
            ...$figures,
            'field_scope' => $field === null ? null : (($field['origin_fallback'] ?? false) === true ? 'origin' : 'page'),
            'field_category' => is_string($field['overall_category'] ?? null) ? mb_substr($field['overall_category'], 0, 20) : null,
            'field_lcp_ms' => ($value = $percentile('LARGEST_CONTENTFUL_PAINT_MS')) === null ? null : (int) $value,
            'field_inp_ms' => ($value = $percentile('INTERACTION_TO_NEXT_PAINT')) === null ? null : (int) $value,
            'field_cls' => ($value = $percentile('CUMULATIVE_LAYOUT_SHIFT_SCORE')) === null ? null : round($value / 100, 3),
        ];
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function problem(int $status, array $json, bool $hasKey): string
    {
        $message = Str::limit(self::redact((string) data_get($json, 'error.message', 'no message')), 300);

        return match (true) {
            $status === 429 && ! $hasKey => 'Google refused the check because no PageSpeed API key is set and the shared allowance for checks without one is used up. Ask the administrator to set FLI_PAGESPEED_KEY.',
            $status === 429 => 'The PageSpeed API key has used its quota for now: '.$message,
            in_array($status, [400, 500], true) && str_contains(mb_strtolower($message), 'lighthouse') => 'Google could not load the page: '.$message,
            default => "Google PageSpeed Insights answered {$status}: {$message}",
        };
    }
}
