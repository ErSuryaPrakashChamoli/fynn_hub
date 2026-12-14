<?php

namespace App\Filament\Resources\Assets\Schemas;

use App\Models\Asset;
use App\Services\Content\AssetLibrary;
use App\Support\Tenancy\TenantContext;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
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
                        TextEntry::make('archived_at')->label('Archived')->dateTime('d M Y')->visible(fn (Asset $record): bool => $record->archived_at !== null),
                    ])
                    ->columnSpan(1),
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
}
