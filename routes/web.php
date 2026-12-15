<?php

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
