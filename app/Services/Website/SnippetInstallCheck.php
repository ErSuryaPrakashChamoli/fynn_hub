<?php

namespace App\Services\Website;

use App\Enums\SnippetInstallStatus;
use App\Models\User;
use App\Models\Website;
use App\Services\Audit\AuditLogger;
use App\Support\Security\OutboundUrlGuard;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks whether a website carries the FLI snippet: fetches one of its
 * pages (the home page unless another is named) and looks in the HTML for
 * the snippet's script with this website's key. Every address, the first
 * and each redirect, goes through the outbound guard, so a site cannot
 * point FLI at an internal address. The result, the page and the time are
 * kept on the website and the check is audited. A tag that a tag manager
 * adds after the page loads is not in the HTML and cannot be seen here.
 */
class SnippetInstallCheck
{
    public const int MaxRedirects = 3;

    public function __construct(private AuditLogger $audit) {}

    public function check(Website $website, ?User $actor = null, ?string $path = null): SnippetInstallStatus
    {
        $url = 'https://'.$website->domain.'/'.ltrim(trim((string) $path), '/');
        [$status, $detail, $checkedUrl] = $this->inspect($website, $url);

        if ($status === SnippetInstallStatus::Missing && $website->last_event_at !== null && $website->last_event_at->gt(now()->subDays(7))) {
            $detail .= ' Events arrived in the last week, so a tag manager may be adding the tag after the page loads.';
        }

        $website->forceFill([
            'install_status' => $status,
            'install_detail' => mb_substr($detail, 0, 300),
            'install_checked_url' => mb_substr($checkedUrl, 0, 500),
            'install_checked_at' => now(),
        ])->save();

        $this->audit->log('website.install_checked', "Snippet on {$website->domain}: {$status->getLabel()}", $website, ['status' => $status->value, 'url' => $checkedUrl], $actor);

        return $status;
    }

    /**
     * @return array{0: SnippetInstallStatus, 1: string, 2: string}
     */
    private function inspect(Website $website, string $url): array
    {
        for ($hop = 0; $hop <= self::MaxRedirects; $hop++) {
            if (($problem = OutboundUrlGuard::problem($url)) !== null) {
                return [SnippetInstallStatus::Unreachable, "FLI may not open {$url}: {$problem}", $url];
            }

            try {
                $response = Http::withUserAgent((string) config('fynnhub.website.install_check_user_agent'))
                    ->timeout((int) config('fynnhub.website.install_check_timeout_seconds'))
                    ->connectTimeout(5)
                    ->withOptions(['allow_redirects' => false])
                    ->accept('text/html,application/xhtml+xml')
                    ->get($url);
            } catch (ConnectionException $exception) {
                return [SnippetInstallStatus::Unreachable, 'The site did not answer: '.Str::limit($exception->getMessage(), 150), $url];
            }

            if ($response->redirect()) {
                $target = $this->resolve((string) $response->header('Location'), $url);

                if ($target === null) {
                    return [SnippetInstallStatus::Unreachable, 'The page redirects to an address that cannot be read.', $url];
                }

                $url = $target;

                continue;
            }

            if ($response->failed()) {
                return [SnippetInstallStatus::Unreachable, "The page answered with HTTP {$response->status()}.", $url];
            }

            return [...$this->find($website, substr($response->body(), 0, (int) config('fynnhub.website.install_check_max_kilobytes') * 1024)), $url];
        }

        return [SnippetInstallStatus::Unreachable, 'The page redirects more than '.self::MaxRedirects.' times.', $url];
    }

    /**
     * @return array{0: SnippetInstallStatus, 1: string}
     */
    private function find(Website $website, string $html): array
    {
        $path = (string) parse_url(route('api.v1.collect.script', ['siteKey' => 'site_000000000000000000000000']), PHP_URL_PATH);
        $pattern = '#'.preg_quote(Str::before($path, 'site_000000000000000000000000'), '#').'(site_[A-Za-z0-9]{24})\.js#';
        preg_match_all($pattern, $html, $matches);
        $keys = array_values(array_unique($matches[1]));

        if (in_array($website->site_key, $keys, true)) {
            return [SnippetInstallStatus::Installed, 'The page loads the FLI tag with this website\'s key.'];
        }

        if ($keys !== []) {
            return [SnippetInstallStatus::WrongKey, 'The page loads the FLI tag with another key ('.implode(', ', $keys).'): replace it with this website\'s tag.'];
        }

        return [SnippetInstallStatus::Missing, 'The page loads, but its HTML does not include the FLI tag.'];
    }

    private function resolve(string $location, string $base): ?string
    {
        if (trim($location) === '') {
            return null;
        }

        try {
            $target = (string) UriResolver::resolve(new Uri($base), new Uri(trim($location)));
        } catch (Throwable) {
            return null;
        }

        return in_array(strtolower((string) parse_url($target, PHP_URL_SCHEME)), ['http', 'https'], true) ? $target : null;
    }
}
