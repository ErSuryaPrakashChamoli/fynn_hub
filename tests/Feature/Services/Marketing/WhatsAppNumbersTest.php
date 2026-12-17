<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsAppNumber;
use App\Models\Workspace;
use App\Services\Marketing\WhatsApp\WhatsAppNumbers;
use App\Services\Monitoring\AlertManager;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret', 'fynnhub.meta.graph_version' => 'v27.0']);
    $this->admin = User::factory()->role(UserRole::Admin)->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
});

/**
 * Answer the phone number lookup as Meta does, from now on (the first fake
 * registered keeps answering, so it reads the latest answer asked for).
 */
function whatsAppNumberAnswers(string $quality = 'GREEN', string $status = 'CONNECTED', int $code = 200): void
{
    app()->instance('tests.whatsapp_number_answer', [$quality, $status, $code]);
    Http::fake(['graph.facebook.com/*' => function () {
        [$quality, $status, $code] = app('tests.whatsapp_number_answer');

        return $code === 200
            ? Http::response(jsonFixture('whatsapp/phone_number', ['PHONE_NUMBER_ID' => '106540352242922', 'QUALITY' => $quality, 'STATUS' => $status]))
            : Http::response(['error' => ['message' => 'Invalid OAuth access token - Cannot parse access token', 'type' => 'OAuthException', 'code' => 190]], $code);
    }]);
}

/**
 * The refusal a call ends with, by field.
 *
 * @return array<string, list<string>>
 */
function whatsAppRefusal(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

it('connects a number once WhatsApp answers for it with the token', function () {
    whatsAppNumberAnswers();

    $number = app(WhatsAppNumbers::class)->connect($this->workspace->id, ' 106540352242922 ', '102290129340398', 'EAAG-system-user-token', $this->admin);

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/106540352242922?')
        && $request['fields'] === 'display_phone_number,verified_name,quality_rating,status'
        && $request['access_token'] === 'EAAG-system-user-token');
    expect($number->fresh())
        ->phone_number_id->toBe('106540352242922')
        ->business_account_id->toBe('102290129340398')
        ->display_phone_number->toBe('+91 98765 00000')
        ->verified_name->toBe('Acme Loans')
        ->quality_rating->toBe('GREEN')
        ->connection_status->toBe('CONNECTED')
        ->access_token->toBe('EAAG-system-user-token')
        ->is_active->toBeTrue()
        ->created_by_user_id->toBe($this->admin->id)
        ->and($number->fresh()->toArray())->not->toHaveKey('access_token')
        ->and(Alert::query()->count())->toBe(0);
});

it('refuses a number WhatsApp does not answer for, and keeps nothing', function () {
    whatsAppNumberAnswers(code: 400);

    expect(whatsAppRefusal(fn () => app(WhatsAppNumbers::class)->connect($this->workspace->id, '106540352242922', '102290129340398', 'EAAG-wrong', $this->admin)))
        ->toBe(['access_token' => ['WhatsApp did not accept this number and token: Meta answered 400: Invalid OAuth access token - Cannot parse access token']])
        ->and(WhatsAppNumber::query()->count())->toBe(0);
});

it('refuses details that cannot be a number\'s', function (array $details, string $field) {
    Http::fake();
    $details = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $details);
    $details += ['workspace_id' => $this->workspace->id, 'phone_number_id' => '106540352242922', 'business_account_id' => '102290129340398', 'access_token' => 'EAAG-system-user-token'];

    expect(whatsAppRefusal(fn () => app(WhatsAppNumbers::class)->connect($details['workspace_id'], $details['phone_number_id'], $details['business_account_id'], $details['access_token'], $this->admin)))->toHaveKey($field);
    Http::assertNothingSent();
})->with([
    'the phone number itself' => [['phone_number_id' => '+91 98765 00000'], 'phone_number_id'],
    'a business account name' => [['business_account_id' => 'Acme Loans'], 'business_account_id'],
    'no token' => [['access_token' => ' '], 'access_token'],
    'a token with spaces' => [['access_token' => 'EAAG token'], 'access_token'],
    'another organization\'s client' => [['workspace_id' => fn () => TenantContext::run(Organization::factory()->create(), fn () => Workspace::factory()->create()->id)], 'workspace_id'],
]);

it('refuses a number already connected anywhere, and a second active number for a client', function () {
    whatsAppNumberAnswers();
    TenantContext::run(Organization::factory()->create(), fn () => WhatsAppNumber::factory()->create(['phone_number_id' => '106540352242922']));
    WhatsAppNumber::factory()->create(['phone_number_id' => '200000000000001', 'display_phone_number' => '+91 98765 11111', 'verified_name' => null]);

    expect(whatsAppRefusal(fn () => app(WhatsAppNumbers::class)->connect($this->workspace->id, '106540352242922', '102290129340398', 'EAAG-token', $this->admin)))
        ->toBe(['phone_number_id' => ['This phone number ID is already connected.']])
        ->and(whatsAppRefusal(fn () => app(WhatsAppNumbers::class)->connect($this->workspace->id, '300000000000001', '102290129340398', 'EAAG-token', $this->admin)))
        ->toBe(['workspace_id' => ['The client already sends from +91 98765 11111. Switch that number off first.']]);
});

it('keeps what each check reports and raises an alert while a number is in trouble', function () {
    $number = WhatsAppNumber::factory()->create(['display_phone_number' => '+91 98765 00000', 'verified_name' => 'Acme Loans']);
    $alerts = fn (): array => Alert::query()->where('status', AlertStatus::Open)->orderBy('key')->pluck('severity', 'key')->map(fn (AlertSeverity $severity): string => $severity->value)->all();

    whatsAppNumberAnswers('RED', 'FLAGGED');
    app(WhatsAppNumbers::class)->check($number);

    expect($number->fresh())->quality_rating->toBe('RED')->connection_status->toBe('FLAGGED')->checked_at->not->toBeNull()
        ->and($alerts())->toBe([
            'whatsapp.quality.'.$number->id => 'warning',
            'whatsapp.status.'.$number->id => 'warning',
        ]);

    whatsAppNumberAnswers(code: 400);
    app(WhatsAppNumbers::class)->check($number);

    expect($number->fresh())->quality_rating->toBe('RED')->last_error->toBe('Meta answered 400: Invalid OAuth access token - Cannot parse access token')
        ->and($alerts())->toHaveKey('whatsapp.number_check.'.$number->id);

    whatsAppNumberAnswers('GREEN', 'CONNECTED');
    app(WhatsAppNumbers::class)->check($number);

    expect($number->fresh()->last_error)->toBeNull()
        ->and($alerts())->toBe([]);
});

it('replaces a token only with one that works, and clears the invalid-token alert', function () {
    $number = WhatsAppNumber::factory()->create(['access_token' => 'EAAG-old']);
    app(AlertManager::class)->raise('whatsapp.token_invalid.'.$number->id, AlertSeverity::Critical, 'The WhatsApp access token is not valid');

    whatsAppNumberAnswers(code: 400);
    expect(whatsAppRefusal(fn () => app(WhatsAppNumbers::class)->replaceToken($number, 'EAAG-also-wrong', $this->admin)))->toHaveKey('access_token')
        ->and($number->fresh()->access_token)->toBe('EAAG-old');

    whatsAppNumberAnswers();
    app(WhatsAppNumbers::class)->replaceToken($number, 'EAAG-new', $this->admin);

    Http::assertSent(fn (Request $request): bool => $request['access_token'] === 'EAAG-new');
    expect($number->fresh()->access_token)->toBe('EAAG-new')
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('switches a number back on only when the client has no other active number', function () {
    $old = WhatsAppNumber::factory()->inactive()->create();
    WhatsAppNumber::factory()->create(['display_phone_number' => '+91 98765 22222', 'verified_name' => null]);

    expect(whatsAppRefusal(fn () => app(WhatsAppNumbers::class)->setActive($old, true)))->toBe(['workspace_id' => ['The client already sends from +91 98765 22222. Switch that number off first.']])
        ->and($old->fresh()->is_active)->toBeFalse();
});

it('checks every active number each day', function () {
    whatsAppNumberAnswers('YELLOW');
    $active = WhatsAppNumber::factory()->create();
    $inactive = WhatsAppNumber::factory()->inactive()->create();

    $this->artisan('fynnhub:whatsapp-check')->assertSuccessful();

    expect($active->fresh()->quality_rating)->toBe('YELLOW')
        ->and($inactive->fresh()->checked_at)->toBeNull();
    Http::assertSentCount(1);

    $this->organization->update(['plan' => Plan::Trial]);
    $this->artisan('fynnhub:whatsapp-check')->assertSuccessful();
    Http::assertSentCount(1);

    config(['fynnhub.meta.app_secret' => null]);
    $this->artisan('fynnhub:whatsapp-check')->expectsOutputToContain('WhatsApp is not configured')->assertSuccessful();
});
