<?php

namespace App\Filament\Resources\Assets\Schemas;

use App\Enums\RenditionKind;
use App\Enums\RenditionStatus;
use App\Models\Asset;
use App\Models\AssetRendition;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Media\VideoProcessor;
use App\Support\Tenancy\TenantContext;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

class AssetInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        ImageEntry::make('preview')
                            ->hiddenLabel()
                            ->state(fn (Asset $record): ?string => app(AssetLibrary::class)->previewUrl($record))
                            ->imageHeight(320)
                            ->visible(fn (Asset $record): bool => $record->currentVersion?->isImage() === true)
                            ->columnSpanFull(),
                        ViewEntry::make('video')
                            ->hiddenLabel()
                            ->view('filament.infolists.asset-video-preview')
                            ->visible(fn (Asset $record): bool => $record->currentVersion?->isVideo() === true && $record->currentVersion->isUsable())
                            ->columnSpanFull(),
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('brand.name')->label('Brand')->placeholder('—'),
                        TextEntry::make('type'),
                        TextEntry::make('tags')->badge()->color('gray')->placeholder('—'),
                        TextEntry::make('collections.name')->label('Collections')->badge()->color('gray')->placeholder('—'),
                        TextEntry::make('description')->placeholder('—')->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpan(2),
                Section::make('File')
                    ->schema([
                        TextEntry::make('currentVersion.original_name')->label('Current file')->placeholder('None yet: waiting for a clean scan'),
                        TextEntry::make('currentVersion.number')->label('Version')->placeholder('—'),
                        TextEntry::make('currentVersion.size')->label('Size')->formatStateUsing(fn (int $state): string => Number::fileSize($state, 1))->placeholder('—'),
                        TextEntry::make('dimensions')
                            ->state(fn (Asset $record): ?string => $record->currentVersion?->width === null ? null : "{$record->currentVersion->width} × {$record->currentVersion->height} px")
                            ->placeholder('—'),
                        TextEntry::make('currentVersion.duration_ms')
                            ->label('Length')
                            ->formatStateUsing(fn (int $state): string => self::length($state))
                            ->visible(fn (Asset $record): bool => $record->currentVersion?->duration_ms !== null),
                        TextEntry::make('currentVersion.codec')
                            ->label('Codec')
                            ->visible(fn (Asset $record): bool => $record->currentVersion?->codec !== null),
                        TextEntry::make('archived_at')->label('Archived')->dateTime('d M Y')->visible(fn (Asset $record): bool => $record->archived_at !== null),
                    ])
                    ->columnSpan(1),
                Section::make('Platform versions')
                    ->description('Made with FFmpeg from the current version: the original stays as it was uploaded. The 9:16, 1:1 and 16:9 versions show the whole picture, with black bars where the shape differs.')
                    ->schema([
                        TextEntry::make('processing')
                            ->hiddenLabel()
                            ->state('FFmpeg is not set up on this server (FLI_FFMPEG_PATH), so videos are not processed.')
                            ->visible(fn (Asset $record): bool => $record->currentVersion?->renditions->isEmpty() === true && ! app(VideoProcessor::class)->isEnabled()),
                        RepeatableEntry::make('renditions')
                            ->hiddenLabel()
                            ->state(fn (Asset $record): Collection => self::renditions($record))
                            ->visible(fn (Asset $record): bool => $record->currentVersion?->renditions->isNotEmpty() === true)
                            ->schema([
                                TextEntry::make('kind')->label('File'),
                                TextEntry::make('status')->badge(),
                                TextEntry::make('frame')
                                    ->state(fn (AssetRendition $record): ?string => $record->width === null ? null : "{$record->width} × {$record->height} px")
                                    ->placeholder('—'),
                                TextEntry::make('size')->formatStateUsing(fn (int $state): string => Number::fileSize($state, 1))->placeholder('—'),
                                TextEntry::make('duration_ms')->label('Length')->formatStateUsing(fn (int $state): string => self::length($state))->placeholder('—'),
                                TextEntry::make('error')
                                    ->color('danger')
                                    ->columnSpanFull()
                                    ->visible(fn (AssetRendition $record): bool => $record->status === RenditionStatus::Failed),
                            ])
                            ->columns(5),
                    ])
                    ->visible(fn (Asset $record): bool => $record->currentVersion?->isVideo() === true && $record->currentVersion->isUsable())
                    ->columnSpanFull(),
                Section::make('Usage rights')
                    ->schema([
                        TextEntry::make('rights'),
                        TextEntry::make('rights_holder')->label('Rights holder')->placeholder('—'),
                        TextEntry::make('license_reference')->label('Licence / reference')->placeholder('—'),
                        TextEntry::make('rights_expire_on')
                            ->label('Rights expire on')
                            ->date('d M Y')
                            ->placeholder('No limit')
                            ->color(fn (Asset $record): ?string => $record->rightsExpired() ? 'danger' : null)
                            ->helperText(fn (Asset $record): ?string => $record->rightsExpired() ? 'Expired: cannot be used in new content.' : null),
                        TextEntry::make('shared_with_client')->label('Visible to the client')->formatStateUsing(fn (bool $state): string => $state ? 'Yes' : 'No'),
                    ])
                    ->columns(5)
                    ->columnSpanFull(),
            ])
            ->columns(3);
    }

    /**
     * The current version's renditions in a fixed order: thumbnail,
     * preview, then the platform versions.
     *
     * @return Collection<int, AssetRendition>
     */
    private static function renditions(Asset $record): Collection
    {
        $order = array_flip(array_map(fn (RenditionKind $kind): string => $kind->value, RenditionKind::cases()));

        return ($record->currentVersion?->renditions ?? collect())
            ->sortBy(fn (AssetRendition $rendition): int => $order[$rendition->kind->value])
            ->values();
    }

    /**
     * A length in milliseconds as minutes and seconds, such as 1:05.
     */
    private static function length(int $milliseconds): string
    {
        $seconds = (int) round($milliseconds / 1000);

        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
}
