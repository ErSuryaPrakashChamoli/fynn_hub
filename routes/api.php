<?php

use App\Http\Controllers\Api\V1\CollectController;
use App\Http\Controllers\Api\V1\LeadController;
use App\Http\Controllers\Api\V1\LmsEventController;
use App\Http\Controllers\Api\V1\PartnerLeadController;
use App\Http\Controllers\Api\V1\PingController;
use App\Http\Controllers\Api\V1\PoolController;
use App\Http\Controllers\Api\V1\WebsiteLeadController;
use App\Http\Controllers\Webhooks\GoogleAdsLeadController;
use App\Http\Controllers\Webhooks\MetaWebhookController;
use App\Http\Controllers\Webhooks\PaymentWebhookController;
use App\Http\Controllers\Webhooks\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/*
| FynnHub machine-to-machine API, v1. Contract: docs/api/openapi.yaml.
| Every v1 route needs a Bearer API key and, unless the client is exempt,
| an X-FynnEdge HMAC signature.
*/

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('ping', PingController::class)
        ->middleware(['fynnhub.client', 'fynnhub.signature', 'throttle:fynnhub-api'])
        ->name('ping');

    Route::post('website/leads', WebsiteLeadController::class)
        ->middleware(['fynnhub.client:website:leads', 'fynnhub.signature', 'throttle:fynnhub-api'])
        ->name('website.leads.store');

    Route::post('leads', PartnerLeadController::class)
        ->middleware(['fynnhub.client:leads:create', 'fynnhub.signature', 'throttle:fynnhub-api'])
        ->name('leads.store');

    Route::middleware(['fynnhub.client:leads:read', 'fynnhub.signature', 'throttle:fynnhub-api'])->group(function (): void {
        Route::get('leads/changes', [LeadController::class, 'changes'])->name('leads.changes');
        Route::get('leads/lookup', [LeadController::class, 'lookup'])->name('leads.lookup');
        Route::get('leads/{id}', [LeadController::class, 'show'])->name('leads.show');
    });

    Route::post('lms/events', LmsEventController::class)
        ->middleware(['fynnhub.client:lms:events', 'fynnhub.signature', 'throttle:fynnhub-api'])
        ->name('lms.events.store');

    Route::get('pool', [PoolController::class, 'index'])
        ->middleware(['fynnhub.client:pool:read', 'fynnhub.signature', 'throttle:fynnhub-api'])
        ->name('pool.index');

    Route::post('pool/claims', [PoolController::class, 'claim'])
        ->middleware(['fynnhub.client:pool:claim', 'fynnhub.signature', 'throttle:fynnhub-api'])
        ->name('pool.claims.store');
});

/*
| Website snippet: public, named by the site key, accepted only from the
| site's own origins and rate limited per address.
*/
Route::prefix('v1/collect')->name('api.v1.collect.')->middleware('throttle:website-collect')->group(function (): void {
    Route::get('{siteKey}.js', [CollectController::class, 'script'])->where('siteKey', 'site_[A-Za-z0-9]{24}')->name('script');
    Route::post('/', [CollectController::class, 'store'])->name('store');
});

Route::prefix('webhooks/meta')->name('webhooks.meta.')->middleware('throttle:meta-webhook')->group(function (): void {
    Route::get('/', [MetaWebhookController::class, 'verify'])->name('verify');
    Route::post('/', [MetaWebhookController::class, 'receive'])->name('receive');
});

/*
| WhatsApp Cloud API: delivery reports, replies and marketing preferences,
| signed with the Meta app secret; the subscription check uses the same
| verify token as Lead Ads.
*/
Route::prefix('webhooks/whatsapp')->name('webhooks.whatsapp.')->middleware('throttle:whatsapp-webhook')->group(function (): void {
    Route::get('/', [MetaWebhookController::class, 'verify'])->name('verify');
    Route::post('/', [WhatsAppWebhookController::class, 'receive'])->name('receive');
});

/*
| Google Ads lead forms: public, authenticated by the `google_key` in the
| body (an API client of the Google Ads kind).
*/
Route::post('webhooks/google-ads', GoogleAdsLeadController::class)
    ->middleware('throttle:google-ads-webhook')
    ->name('webhooks.google-ads.receive');

/*
| The payment provider's notifications about FLI subscriptions, signed by
| the provider.
*/
Route::post('webhooks/payments', PaymentWebhookController::class)
    ->middleware('throttle:payment-webhook')
    ->name('webhooks.payments.receive');
