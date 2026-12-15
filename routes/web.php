<?php

use App\Http\Controllers\Finance\ProposalResponseController;
use App\Http\Controllers\Marketing\UnsubscribeController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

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
