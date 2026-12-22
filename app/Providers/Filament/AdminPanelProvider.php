<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\AcceptInvitation;
use App\Filament\Pages\Auth\CompleteSignup;
use App\Filament\Pages\Auth\RequestSignup;
use App\Filament\Pages\Tenancy\EditOrganizationProfile;
use App\Filament\Pages\Tenancy\RegisterOrganization;
use App\Filament\Support\SubscriptionBanner;
use App\Http\Middleware\EnforceOrganizationSecurity;
use App\Http\Middleware\SetTenantContext;
use App\Models\Organization;
use App\Services\Platform\SelfSignup;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    /**
     * FynnEdge blue (#14688f at 600). Written out because Color::hex() keeps
     * only the hue and returns a much brighter blue.
     *
     * @var array<int, string>
     */
    private const array BrandBlue = [
        50 => 'oklch(0.977 0.012 235)',
        100 => 'oklch(0.948 0.026 235)',
        200 => 'oklch(0.900 0.050 235)',
        300 => 'oklch(0.830 0.080 235)',
        400 => 'oklch(0.735 0.105 235)',
        500 => 'oklch(0.587 0.108 235)',
        600 => 'oklch(0.489 0.097 235)',
        700 => 'oklch(0.428 0.086 236)',
        800 => 'oklch(0.372 0.072 238)',
        900 => 'oklch(0.322 0.060 242)',
        950 => 'oklch(0.238 0.047 248)',
    ];

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName(config('app.name'))
            ->brandLogo(fn (): View => view('filament.brand'))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg'))
            ->sidebarWidth('16.5rem')
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth('fh-main')
            ->tenant(Organization::class, slugAttribute: 'slug', ownershipRelationship: 'organization')
            ->tenantRegistration(RegisterOrganization::class)
            ->tenantProfile(EditOrganizationProfile::class)
            ->tenantMiddleware([SetTenantContext::class, EnforceOrganizationSecurity::class], isPersistent: true)
            ->searchableTenantMenu()
            // Pages outside an organization, such as the profile, cannot show it.
            ->tenantMenu(fn (): bool => Filament::getTenant() !== null)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->login()
            ->routes(function (): void {
                Route::middleware('throttle:30,1')->group(function (): void {
                    Route::get('invitations/{token}', AcceptInvitation::class)->name('invitations.show');
                    Route::get('signup', RequestSignup::class)->name('signup.show');
                    Route::get('signup/{token}', CompleteSignup::class)->name('signup.complete');
                });
            })
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn (): string => app(SelfSignup::class)->isOpen() ? view('filament.signup-link')->render() : '')
            ->profile(isSimple: false)
            ->multiFactorAuthentication(
                [AppAuthentication::make()->recoverable()],
                isRequired: fn (): bool => (bool) config('fynnhub.security.require_mfa'),
            )
            ->colors([
                'primary' => self::BrandBlue,
                'gray' => Color::Slate,
            ])
            ->renderHook(PanelsRenderHook::SIMPLE_LAYOUT_START, fn (): View => view('filament.auth-panel'))
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): string => app(SubscriptionBanner::class)->render())
            ->databaseNotifications()
            ->databaseNotificationsPolling('60s')
            ->navigationGroups([
                'Leads' => NavigationGroup::make('Leads'),
                'Clients' => NavigationGroup::make(fn (): string => Filament::getTenant() instanceof Organization && ! Filament::getTenant()->isAgency() ? 'Brands' : 'Clients'),
                'Content' => NavigationGroup::make('Content'),
                NavigationGroup::make('Marketing'),
                NavigationGroup::make('Finance'),
                NavigationGroup::make('Integrations'),
                NavigationGroup::make('Monitoring'),
                NavigationGroup::make('Reports'),
                NavigationGroup::make('Configuration')->collapsed(),
                NavigationGroup::make('Administration')->collapsed(),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
