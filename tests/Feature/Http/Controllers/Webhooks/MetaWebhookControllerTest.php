<?php

use App\Enums\InboundChannel;
use App\Jobs\FetchMetaLead;
use App\Models\InboundMessage;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config([
        'fynnhub.meta.app_id' => '1234',
        'fynnhub.meta.app_secret' => 'meta-app-secret',
        'fynnhub.meta.webhook_verify_token' => 'verify-me',
    ]);
});

function postMetaWebhook(array $payload, ?string $signature = null): TestResponse
{
    $body = json_encode($payload);
    $signature ??= 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret');

    return test()->call('POST', '/api/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $signature], $body);
}

it('answers Meta\'s subscription check with the challenge when the verify token matches', function () {
    $this->get('/api/webhooks/meta?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444')
        ->assertOk()
        ->assertSeeText('1158201444');

    $this->get('/api/webhooks/meta?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')->assertForbidden();
});

it('refuses notifications without a valid app-secret signature and stores nothing', function () {
    Queue::fake();

    postMetaWebhook(jsonFixture('meta/webhook_leadgen', ['LEADGEN_ID' => '9001', 'PAGE_ID' => '1', 'FORM_ID' => '2']), 'sha256=forged')
        ->assertForbidden();

    expect(InboundMessage::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('records the notification and each lead before acknowledging, and queues one fetch per lead', function () {
    Queue::fake();
    $payload = jsonFixture('meta/webhook_leadgen', ['LEADGEN_ID' => '9001', 'PAGE_ID' => '1', 'FORM_ID' => '2']);

    postMetaWebhook($payload)->assertOk()->assertSeeText('EVENT_RECEIVED');
    postMetaWebhook($payload)->assertOk();

    expect(InboundMessage::query()->where('channel', InboundChannel::MetaWebhook)->count())->toBe(2)
        ->and(InboundMessage::query()->where('channel', InboundChannel::MetaLead)->sole()->external_id)->toBe('9001');

    Queue::assertPushedOn('meta', FetchMetaLead::class);
    Queue::assertPushed(FetchMetaLead::class, 1);
});
