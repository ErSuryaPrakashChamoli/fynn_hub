<?php

namespace App\Filament\Resources\ContentItems\Schemas;

use App\Enums\ContentPlatform;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\Deliverables\DeliverableResource;
use App\Models\Asset;
use App\Models\ContentItem;
use App\Services\Content\AssetLibrary;
use App\Support\Tenancy\TenantContext;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;

class ContentItemInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Brief')
                    ->schema([
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('brand.name')->label('Brand')->placeholder('—'),
                        TextEntry::make('format'),
                        TextEntry::make('platforms')
                            ->badge()
                            ->color('gray')
                            ->formatStateUsing(fn (string $state): string => ContentPlatform::tryFrom($state)?->getLabel() ?? $state)
                            ->placeholder('—'),
                        TextEntry::make('objective')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('brief')
                            ->placeholder('No brief yet')
                            ->formatStateUsing(fn (string $state): string => nl2br(e($state)))
                            ->html()
                            ->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpan(2),
                Section::make('Progress')
                    ->schema([
                        TextEntry::make('stage')->badge(),
                        TextEntry::make('current_version')->label('Version')->formatStateUsing(fn (int $state): string => $state === 0 ? 'Not submitted yet' : (string) $state),
                        TextEntry::make('planned_publish_on')->label('Planned publication')->date('d M Y')->placeholder('—'),
                        TextEntry::make('due_on')->label('Draft due')->date('d M Y')->placeholder('—')
                            ->color(fn (ContentItem $record): ?string => $record->isOverdue() ? 'danger' : null),
                        TextEntry::make('assignee.name')->label('Produced by')->placeholder('Not assigned'),
                        TextEntry::make('reviewer.name')->label('Reviewed by')->placeholder('Account manager'),
                        TextEntry::make('approved_at')->label('Approved')->dateTime('d M Y, H:i')->placeholder('—')
                            ->helperText(fn (ContentItem $record): ?string => $record->approvedBy?->name),
                        TextEntry::make('deliverable.title')
                            ->label('Deliverable')
                            ->placeholder('—')
                            ->url(fn (ContentItem $record): ?string => $record->deliverable !== null && DeliverableResource::canView($record->deliverable) ? DeliverableResource::getUrl('view', ['record' => $record->deliverable]) : null),
                    ])
                    ->columnSpan(1),
                Section::make('Current draft')
                    ->schema([
                        TextEntry::make('body')
                            ->hiddenLabel()
                            ->placeholder('Nothing submitted yet')
                            ->formatStateUsing(fn (string $state): string => nl2br(e($state)))
                            ->html()
                            ->columnSpanFull(),
                        ImageEntry::make('previews')
                            ->label('Images')
                            ->state(fn (ContentItem $record): array => self::assets($record)
                                ->map(fn (Asset $asset): ?string => app(AssetLibrary::class)->previewUrl($asset))
                                ->filter()
                                ->values()
                                ->all())
                            ->imageHeight(160)
                            ->visible(fn (ContentItem $record): bool => self::assets($record)->isNotEmpty()),
                        TextEntry::make('assets')
                            ->label('Assets')
                            ->state(fn (ContentItem $record): array => self::assets($record)->pluck('title')->all())
                            ->badge()
                            ->color('gray')
                            ->url(fn (ContentItem $record): ?string => AssetResource::canViewAny() ? AssetResource::getUrl('index') : null)
                            ->placeholder('None'),
                    ])
                    ->columnSpanFull(),
            ])
            ->columns(3);
    }

    /**
     * The current draft's assets the viewer may see.
     *
     * @return Collection<int, Asset>
     */
    private static function assets(ContentItem $item): Collection
    {
        if (blank($item->asset_ids)) {
            return collect();
        }

        return Asset::query()->with('currentVersion')->whereKey($item->asset_ids)->where('workspace_id', $item->workspace_id)->orderBy('title')->get();
    }
}
