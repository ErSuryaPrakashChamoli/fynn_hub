<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Enums\RenditionKind;
use App\Enums\RenditionStatus;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Support\DomainRules;
use App\Models\Asset;
use App\Models\AssetRendition;
use App\Models\User;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Media\VideoProcessor;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
            Action::make('downloadPlatformVersion')
                ->label('Download platform version')
                ->icon(Heroicon::OutlinedFilm)
                ->color('gray')
                ->authorize('download')
                ->visible(fn (): bool => $this->readyRenditions() !== [])
                ->schema([
                    Select::make('rendition')
                        ->label('Version')
                        ->options(fn (): array => $this->readyRenditions())
                        ->required(),
                ])
                ->action(function (array $data): StreamedResponse {
                    $rendition = $this->record->currentVersion?->renditions->firstWhere('id', (int) $data['rendition']);
                    assert($rendition instanceof AssetRendition);

                    return DomainRules::attempt(fn () => app(AssetLibrary::class)->downloadRendition($this->record, $rendition, $this->user()), 'Not available');
                }),
            Action::make('processVideo')
                ->label('Process video again')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => $this->canProcessAgain())
                ->requiresConfirmation()
                ->modalDescription('FFmpeg makes the missing and failed files again. Ready files and the original are not touched.')
                ->action(function (): void {
                    $version = $this->record->currentVersion;
                    $queued = $version === null ? 0 : app(VideoProcessor::class)->queue($version, retry: true);
                    $this->record->refresh();

                    Notification::make()->title($queued === 1 ? '1 file queued' : "{$queued} files queued")->success()->send();
                }),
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

    /**
     * The current video's ready platform versions, as id => label.
     *
     * @return array<int, string>
     */
    private function readyRenditions(): array
    {
        $version = $this->record->currentVersion;

        if ($version === null || ! $version->isUsable()) {
            return [];
        }

        return $version->renditions
            ->filter(fn (AssetRendition $rendition): bool => $rendition->kind->isPlatformVersion() && $rendition->isReady())
            ->sortBy(fn (AssetRendition $rendition): int => array_search($rendition->kind, $rendition->kind::cases(), true))
            ->mapWithKeys(fn (AssetRendition $rendition): array => [$rendition->getKey() => $rendition->kind->getLabel()])
            ->all();
    }

    /**
     * Whether the current video has files FFmpeg could still make: none
     * yet (uploaded before FFmpeg was set up) or some that failed.
     */
    private function canProcessAgain(): bool
    {
        $version = $this->record->currentVersion;

        if ($version === null || ! $version->isVideo() || ! $version->isUsable() || ! app(VideoProcessor::class)->isEnabled()) {
            return false;
        }

        return $version->renditions->count() < count(RenditionKind::cases())
            || $version->renditions->contains(fn (AssetRendition $rendition): bool => $rendition->status === RenditionStatus::Failed);
    }

    private function user(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }
}
