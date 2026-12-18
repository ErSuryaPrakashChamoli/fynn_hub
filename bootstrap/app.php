<?php

use App\Http\Middleware\AuthenticateApiClient;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyFynnEdgeSignature;
use App\Services\Monitoring\ErrorTracker;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Local LMS simulator: never registered in production.
            if (config('fynnhub.mocks.enabled') && ! app()->isProduction()) {
                Route::middleware('api')->prefix('mock/lms')->name('mock.lms.')->group(base_path('routes/mock.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'fynnhub.client' => AuthenticateApiClient::class,
            'fynnhub.signature' => VerifyFynnEdgeSignature::class,
        ]);

        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->report(function (Throwable $error): void {
            app(ErrorTracker::class)->record($error);
        });
    })->create();
