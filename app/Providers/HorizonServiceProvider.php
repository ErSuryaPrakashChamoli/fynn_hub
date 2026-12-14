<?php

namespace App\Providers;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        if (filled($alertEmail = config('fynnhub.monitoring.alert_email'))) {
            Horizon::routeMailNotificationsTo($alertEmail);
        }
    }

    /**
     * Register the Horizon gate.
     *
     * Outside the local environment, only users whose role grants
     * "horizon.view" (Super Admin, Integration Admin) may open /horizon.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn (?User $user = null): bool => $user?->hasPermission(Permission::ViewHorizon) === true);
    }
}
