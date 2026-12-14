<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Support\DomainRules;
use App\Models\Asset;
use App\Models\User;
use App\Services\Content\AssetLibrary;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * @property Asset $record
 */
class ViewAsset extends ViewRecord
{
    protected static string $resource = AssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AssetResource::downloadAction(),
            Action::make('newVersion')
                ->label('Upload new version')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => $this->record->archived_at === null)
                ->schema([
                    AssetResource::fileUpload('file'),
                    Textarea::make('notes')->label('What changed')->rows(2)->maxLength(500),
                ])
                ->action(function (array $data): void {
                    $version = DomainRules::attempt(fn () => app(AssetLibrary::class)->addVersion(
                        $this->record,
                        (string) $data['file'],
                        (string) ($data['original_name'] ?? basename((string) $data['file'])),
                        $this->user(),
                        $data['notes'] ?? null,
                    ));
                    $this->record->refresh();

                    Notification::make()
                        ->title("Version {$version->number} uploaded")
                        ->body($version->fresh()?->isUsable() ? null : 'It becomes current once the malware scan passes.')
                        ->success()
                        ->send();
                }),
            Action::make('archive')
                ->icon(Heroicon::OutlinedArchiveBox)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => $this->record->archived_at === null)
                ->requiresConfirmation()
                ->modalDescription('Archived assets leave the library and cannot be put into new content. Existing content keeps them.')
                ->action(function (): void {
                    app(AssetLibrary::class)->archive($this->record, $this->user());
                    Notification::make()->title('Archived')->success()->send();
                }),
            Action::make('restore')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => $this->record->archived_at !== null)
                ->action(function (): void {
                    app(AssetLibrary::class)->restore($this->record, $this->user());
                    Notification::make()->title('Restored')->success()->send();
                }),
            EditAction::make(),
        ];
    }

    private function user(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }
}
