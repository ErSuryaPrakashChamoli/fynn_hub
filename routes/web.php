<?php

use App\Http\Controllers\Finance\ProposalResponseController;
use App\Http\Controllers\Finance\SubscriptionPaymentController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Integrations\AdPlatformOAuthController;
use App\Http\Controllers\Integrations\GoogleOAuthController;
use App\Http\Controllers\Marketing\LinkController;
use App\Http\Controllers\Marketing\UnsubscribeController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

/*
| FynnHub has no public home page: visitors go to the panel, which asks
| guests to sign in and takes members to their organization.
*/
Route::get('/', fn (): RedirectResponse => redirect()->route('filament.admin.tenant'))->name('home');

/*
| For an outside uptime check: 503 while something behind FLI is down. No
| session, which lives in Redis and may be what is down.
*/
Route::get('health', HealthController::class)
    ->withoutMiddleware('web')
    ->name('health');

/*
| Unsubscribe links in marketing messages: signed, public, and open to
| mail clients' one-click POST (so without a CSRF token).
*/
Route::get('unsubscribe/{message}', [UnsubscribeController::class, 'show'])
    ->whereNumber('message')
    ->middleware(['signed', 'throttle:60,1'])
    ->name('marketing.unsubscribe');

Route::post('unsubscribe/{message}', [UnsubscribeController::class, 'store'])
    ->whereNumber('message')
    ->middleware(['signed', 'throttle:60,1'])
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->name('marketing.unsubscribe.store');

/*
| Links in marketing emails: signed for one message and one address, so
| the redirect goes only where the email pointed.
*/
Route::get('links/{message}', LinkController::class)
    ->whereNumber('message')
    ->middleware(['signed', 'throttle:120,1'])
    ->name('marketing.link');

/*
| A proposal's private page: signed, public, answered once with an
| ordinary form (so with a CSRF token).
*/
Route::get('proposals/{proposal}', [ProposalResponseController::class, 'show'])
    ->whereNumber('proposal')
    ->middleware(['signed', 'throttle:60,1'])
    ->name('proposals.show');

Route::post('proposals/{proposal}', [ProposalResponseController::class, 'answer'])
    ->whereNumber('proposal')
    ->middleware(['signed', 'throttle:10,1'])
    ->name('proposals.answer');

/*
| Paying for a subscription: a signed page to choose the plan on, which
| also works for a suspended organization, the page the payer comes back
| to (named by an unguessable reference) and the signed invoice.
*/
Route::get('subscription/pay/{organization}', [SubscriptionPaymentController::class, 'choose'])
    ->whereNumber('organization')
    ->middleware(['signed', 'throttle:60,1'])
    ->name('subscription.pay');

Route::post('subscription/pay/{organization}', [SubscriptionPaymentController::class, 'start'])
    ->whereNumber('organization')
    ->middleware(['signed', 'throttle:10,1'])
    ->name('subscription.pay.start');

Route::get('subscription/payments/{reference}', [SubscriptionPaymentController::class, 'show'])
    ->whereUlid('reference')
    ->middleware('throttle:30,1')
    ->name('subscription.payment');

Route::get('subscription/payments/{reference}/invoice', [SubscriptionPaymentController::class, 'invoice'])
    ->whereUlid('reference')
    ->middleware(['signed', 'throttle:60,1'])
    ->name('subscription.invoice');

/*
| Connecting a Google account: the panel sends a member to Google's
| consent screen, and Google sends them back to the callback, which is the
| redirect URI registered for FLI's OAuth client.
*/
Route::get('oauth/google/connect/{organization:slug}', [GoogleOAuthController::class, 'connect'])
    ->middleware('throttle:20,1')
    ->name('google.connect');

Route::get('oauth/google/callback', [GoogleOAuthController::class, 'callback'])
    ->middleware('throttle:20,1')
    ->name('google.callback');

/*
| Connecting a LinkedIn member or a Microsoft Advertising user the same
| way, through FLI's app with that platform; the callback is the redirect
| URL registered for the app.
*/
Route::get('oauth/{platform}/connect/{organization:slug}', [AdPlatformOAuthController::class, 'connect'])
    ->where('platform', 'linkedin|microsoft')
    ->middleware('throttle:20,1')
    ->name('ad-platforms.connect');

Route::get('oauth/{platform}/callback', [AdPlatformOAuthController::class, 'callback'])
    ->where('platform', 'linkedin|microsoft')
    ->middleware('throttle:20,1')
    ->name('ad-platforms.callback');
