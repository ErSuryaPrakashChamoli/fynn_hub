<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Models\Organization;
use App\Models\User;
use App\Services\Platform\OnboardingSteps;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * The first steps of a new organization, for its owners, until they are
 * done or the owner hides them.
 */
class GettingStarted extends Page
{
    protected string $view = 'filament.pages.getting-started';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static ?int $navigationSort = -1;

    protected static ?string $title = 'Getting started';

    protected static ?string $slug = 'getting-started';

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ManageOrganization->value);
    }

    public static function shouldRegisterNavigation(): bool
    {
        $organization = TenantContext::organization();

        return $organization !== null && self::canAccess()
            && ($organization->settings['getting_started_hidden'] ?? false) !== true
            && collect(self::steps($organization))->contains('done', false);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('hide')
                ->label('Hide these steps')
                ->color('gray')
                ->requiresConfirmation()
                ->action(function (): void {
                    abort_unless(self::canAccess(), 403);
                    $organization = TenantContext::organization();
                    $organization->update(['settings' => [...$organization->settings ?? [], 'getting_started_hidden' => true]]);
                    $this->redirect(Dashboard::getUrl());
                }),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return ['steps' => self::steps(TenantContext::organization())];
    }

    /**
     * @return list<array{title: string, detail: string, url: ?string, done: bool}>
     */
    private static function steps(Organization $organization): array
    {
        /** @var User $user */
        $user = Auth::user();

        return app(OnboardingSteps::class)->for($organization, $user);
    }
}
