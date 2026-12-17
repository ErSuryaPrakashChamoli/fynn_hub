<?php

use App\Enums\SnippetInstallStatus;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Website;
use App\Services\Website\SnippetInstallCheck;
use App\Services\Website\WebsiteSnippet;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config(['fynnhub.integrations.allow_private_hosts' => false]);
    $this->website = Website::factory()->create(['domain' => 'acme.test']);
    $this->user = User::factory()->admin()->create();
    $this->check = app(SnippetInstallCheck::class);
});

function pageWith(string $head): string
{
    return '<!doctype html><html><head><title>Acme</title>'.$head.'</head><body><h1>Loans</h1></body></html>';
}

it('finds the website\'s tag on its home page and records the result, the page and the time', function () {
    Http::fake(['https://acme.test/' => Http::response(pageWith(app(WebsiteSnippet::class)->tag($this->website)), 200, ['Content-Type' => 'text/html'])]);

    expect($this->check->check($this->website, $this->user))->toBe(SnippetInstallStatus::Installed)
        ->and($this->website->fresh())
        ->install_status->toBe(SnippetInstallStatus::Installed)
        ->install_checked_url->toBe('https://acme.test/')
        ->install_checked_at->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'website.install_checked')->sole()->properties)->toMatchArray(['status' => 'installed']);
});

it('follows redirects through the outbound guard to the page that carries the tag', function () {
    Http::fake([
        'https://acme.test/loans' => Http::response('', 301, ['Location' => 'https://www.acme.test/loans/']),
        'https://www.acme.test/loans/' => Http::response(pageWith(app(WebsiteSnippet::class)->tag($this->website)), 200, ['Content-Type' => 'text/html']),
    ]);

    expect($this->check->check($this->website, $this->user, '/loans'))->toBe(SnippetInstallStatus::Installed)
        ->and($this->website->fresh()->install_checked_url)->toBe('https://www.acme.test/loans/');
});

it('never follows a redirect to an address FLI may not call', function () {
    Http::fake(['https://acme.test/' => Http::response('', 302, ['Location' => 'https://169.254.169.254/latest/meta-data/'])]);

    expect($this->check->check($this->website, $this->user))->toBe(SnippetInstallStatus::Unreachable)
        ->and($this->website->fresh()->install_detail)->toContain('169.254.169.254');

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '169.254.169.254'));
});

it('refuses a website whose address is private, without calling it', function () {
    Http::fake();
    $this->website->update(['domain' => '10.0.0.5']);

    expect($this->check->check($this->website, $this->user))->toBe(SnippetInstallStatus::Unreachable);
    Http::assertNothingSent();
});

it('names another site\'s key, a missing tag, an error page and too many redirects', function (Closure $response, SnippetInstallStatus $status, string $detail) {
    Http::fake(['acme.test/*' => $response()]);

    expect($this->check->check($this->website, $this->user))->toBe($status)
        ->and($this->website->fresh()->install_detail)->toContain($detail);
})->with([
    'another key' => [fn () => Http::response(pageWith('<script src="https://fli.example/api/v1/collect/site_AAAAAAAAAAAAAAAAAAAAAAAA.js" async></script>'), 200), SnippetInstallStatus::WrongKey, 'site_AAAAAAAAAAAAAAAAAAAAAAAA'],
    'no tag' => [fn () => Http::response(pageWith(''), 200), SnippetInstallStatus::Missing, 'does not include the FLI tag'],
    'error page' => [fn () => Http::response('Down', 503), SnippetInstallStatus::Unreachable, 'HTTP 503'],
    'redirect loop' => [fn () => Http::response('', 302, ['Location' => 'https://acme.test/again']), SnippetInstallStatus::Unreachable, 'more than 3 times'],
]);

it('says a tag manager may add the tag when events arrive but the HTML has none', function () {
    Http::fake(['https://acme.test/' => Http::response(pageWith(''), 200)]);
    $this->website->forceFill(['last_event_at' => now()->subHours(2)])->save();

    $this->check->check($this->website, $this->user);

    expect($this->website->fresh()->install_detail)->toContain('tag manager');
});
