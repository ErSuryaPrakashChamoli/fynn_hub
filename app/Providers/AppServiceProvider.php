<?php

namespace App\Providers;

use App\Enums\Permission;
use App\Models\ApiClient;
use App\Models\User;
use App\Services\Lms\FakeLmsClient;
use App\Services\Lms\HttpLmsClient;
use App\Services\Lms\LmsClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LmsClient::class, function (Application $app): LmsClient {
            if (config('fynnhub.lms.driver') === 'fake' && ! $app->isProduction()) {
                return $app->make(FakeLmsClient::class);
            }

            return $app->make(HttpLmsClient::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        Password::defaults(fn (): Password => $this->app->isProduction()
            ? Password::min(12)->letters()->mixedCase()->numbers()->symbols()
            : Password::min(8));

        $this->registerPermissionGates();
        $this->registerRateLimiters();
    }

    /**
     * One gate per permission, named by its value (for example `leads.reveal`),
     * so `Gate::allows(Permission::RevealContactDetails->value)` and
     * `@can('leads.reveal')` both work.
     */
    private function registerPermissionGates(): void
    {
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, fn (User $user): bool => $user->hasPermission($permission));
        }
    }

    private function registerRateLimiters(): void
    {
        RateLimiter::for('fynnhub-api', function (Request $request): Limit {
            $client = $request->attributes->get('api_client');

            return Limit::perMinute((int) config('fynnhub.api.rate_limit_per_minute'))
                ->by($client instanceof ApiClient ? 'client:'.$client->getKey() : 'ip:'.$request->ip());
        });

        RateLimiter::for('meta-webhook', fn (Request $request): Limit => Limit::perMinute(600)->by($request->ip()));
    }
}
