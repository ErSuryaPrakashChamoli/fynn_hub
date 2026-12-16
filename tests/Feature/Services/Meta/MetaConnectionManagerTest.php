<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\MetaConnectionStatus;
use App\Models\Alert;
use App\Models\MetaConnection;
use App\Services\Meta\MetaConnectionManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret', 'fynnhub.meta.token_warning_days' => 10]);
    $this->freezeTime();
    $this->connection = MetaConnection::factory()->create(['name' => 'FynnEdge Business']);
});

/**
 * Meta's debug_token answer for a valid token.
 *
 * @param  list<string>  $scopes
 * @return array{data: array{is_valid: bool, expires_at: int, scopes: list<string>}}
 */
function validMetaToken(?int $expiresAt, array $scopes = MetaConnectionManager::RequiredScopes): array
{
    return ['data' => ['is_valid' => true, 'expires_at' => $expiresAt ?? 0, 'scopes' => $scopes]];
}

/**
 * Meta answers debug_token with these bodies, one per check, in order.
 *
 * @param  array<string, mixed>  ...$answers
 */
function metaTokenAnswers(array ...$answers): void
{
    $sequence = Http::sequence();

    foreach ($answers as $answer) {
        $sequence->push($answer);
    }

    Http::fake(['graph.facebook.com/*debug_token*' => $sequence]);
}

function openAlert(string $key): ?Alert
{
    return Alert::query()->where('key', $key)->where('status', AlertStatus::Open)->first();
}

it('warns before a token expires and clears the warning once it is renewed', function () {
    metaTokenAnswers(validMetaToken(now()->addDays(5)->getTimestamp()), validMetaToken(now()->addDays(60)->getTimestamp()));

    expect(app(MetaConnectionManager::class)->checkToken($this->connection))->toBe(MetaConnectionStatus::Expiring)
        ->and($this->connection->fresh()->token_expires_at->getTimestamp())->toBe(now()->addDays(5)->getTimestamp())
        ->and(openAlert('meta.token_expiring.'.$this->connection->id))->severity->toBe(AlertSeverity::Warning);

    expect(app(MetaConnectionManager::class)->checkToken($this->connection))->toBe(MetaConnectionStatus::Active)
        ->and(openAlert('meta.token_expiring.'.$this->connection->id))->toBeNull();
});

it('treats a token that never expires as active', function () {
    metaTokenAnswers(validMetaToken(null));

    expect(app(MetaConnectionManager::class)->checkToken($this->connection))->toBe(MetaConnectionStatus::Active)
        ->and($this->connection->fresh()->token_expires_at)->toBeNull()
        ->and(openAlert('meta.token_expiring.'.$this->connection->id))->toBeNull();
});

it('marks a revoked token invalid with a critical alert', function () {
    Http::fake(['graph.facebook.com/*debug_token*' => Http::response(['data' => [
        'is_valid' => false,
        'error' => ['message' => 'The user has not authorized application 1234.'],
    ]])]);

    expect(app(MetaConnectionManager::class)->checkToken($this->connection))->toBe(MetaConnectionStatus::Invalid)
        ->and($this->connection->fresh())
        ->status->toBe(MetaConnectionStatus::Invalid)
        ->last_error->toBe('The user has not authorized application 1234.')
        ->and(openAlert('meta.token_invalid.'.$this->connection->id))->severity->toBe(AlertSeverity::Critical);
});

it('names the permissions a token lacks', function () {
    metaTokenAnswers(validMetaToken(null, ['pages_show_list', 'pages_read_engagement']));

    app(MetaConnectionManager::class)->checkToken($this->connection);

    expect($this->connection->fresh()->last_error)->toBe('Missing permissions: leads_retrieval, pages_manage_metadata, ads_read')
        ->and(openAlert('meta.missing_scopes.'.$this->connection->id))->not->toBeNull();
});
