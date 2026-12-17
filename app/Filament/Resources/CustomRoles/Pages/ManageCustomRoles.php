<?php

namespace App\Filament\Resources\CustomRoles\Pages;

use App\Filament\Resources\CustomRoles\CustomRoleResource;
use App\Filament\Support\DomainRules;
use App\Models\CustomRole;
use App\Models\User;
use App\Services\Platform\CustomRoles;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class ManageCustomRoles extends ManageRecords
{
    protected static string $resource = CustomRoleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('installStandardRoles')
                ->label('Add the production roles')
                ->icon(Heroicon::OutlinedSparkles)
                ->color('gray')
                ->modalDescription('Adds content writer, graphic designer, video editor, social media executive, reviewer, marketing manager and marketing head, each with suggested permissions you can change. Roles you already have keep their settings.')
                ->visible(fn (): bool => Gate::allows('create', CustomRole::class))
                ->action(function (): void {
                    abort_unless(Gate::allows('create', CustomRole::class), 403);

                    /** @var User $actor */
                    $actor = Filament::auth()->user();
                    $added = DomainRules::attempt(fn (): int => app(CustomRoles::class)->installStandardRoles($actor));

                    Notification::make()
                        ->title($added === 0 ? 'You already have every production role' : "Added {$added} production roles")
                        ->success()
                        ->send();
                }),
            CreateAction::make()
                ->using(fn (array $data): CustomRole => CustomRoleResource::save(null, $data)),
        ];
    }
}
