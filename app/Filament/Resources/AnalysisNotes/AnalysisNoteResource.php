<?php

namespace App\Filament\Resources\AnalysisNotes;

use App\Enums\AnalysisKind;
use App\Enums\Feature;
use App\Filament\Resources\AnalysisNotes\Pages\ListAnalysisNotes;
use App\Filament\Resources\AnalysisNotes\Pages\ViewAnalysisNote;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\AnalysisNote;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Analysis the AI drafted from SEO, paid campaign, post and lead figures,
 * each beside the figures it was given. A draft says so until a member has
 * checked it. Drafts are asked for where the figures are shown.
 */
class AnalysisNoteResource extends Resource
{
    protected static ?string $model = AnalysisNote::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 19;

    protected static ?string $navigationLabel = 'Analysis notes';

    protected static ?string $modelLabel = 'analysis note';

    protected static ?string $recordTitleAttribute = 'title';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::AiDrafting) && parent::canAccess();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('kind')->label('About'),
                        TextEntry::make('workspace.name')->label(fn (): string => self::workspaceLabel())->placeholder('All'),
                        TextEntry::make('period')->label('Days')->state(fn (AnalysisNote $record): string => $record->periodLabel() ?? 'As of '.$record->created_at->setTimezone(TenantContext::timezone())->format('d M Y')),
                        TextEntry::make('createdBy.name')->label('Asked for by')->placeholder('—'),
                        TextEntry::make('state')->label('Checked')->badge()
                            ->state(fn (AnalysisNote $record): string => $record->isChecked() ? 'Checked by '.($record->checkedBy?->name ?? 'a former member').', '.$record->checked_at->setTimezone(TenantContext::timezone())->format('d M Y') : 'AI draft, not checked')
                            ->color(fn (AnalysisNote $record): string => $record->isChecked() ? 'success' : 'warning'),
                    ])
                    ->columns(5)
                    ->columnSpanFull(),
                Section::make(fn (AnalysisNote $record): string => $record->isChecked() ? 'Note' : 'AI draft')
                    ->description(fn (AnalysisNote $record): ?string => $record->isChecked() ? null : 'Written by AI from the figures below. It can be wrong: check every statement against them before you rely on it or pass it on.')
                    ->schema([
                        TextEntry::make('body')->hiddenLabel()->formatStateUsing(fn (string $state): HtmlString => new HtmlString(nl2br(e($state)))),
                    ])
                    ->columnSpanFull(),
                Section::make('Figures')
                    ->description('As they were when the AI was asked. The AI was given these and nothing else.')
                    ->schema([
                        ViewEntry::make('figures')->hiddenLabel()->view('filament.infolists.analysis-figures'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'createdBy']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('title')->searchable()->wrap()->description(fn (AnalysisNote $record): ?string => $record->periodLabel()),
                TextColumn::make('kind')->label('About'),
                TextColumn::make('workspace.name')->label(fn (): string => self::workspaceLabel())->placeholder('All'),
                TextColumn::make('state')->label('Checked')->badge()
                    ->state(fn (AnalysisNote $record): string => $record->isChecked() ? 'Checked' : 'AI draft, not checked')
                    ->color(fn (AnalysisNote $record): string => $record->isChecked() ? 'success' : 'warning'),
                TextColumn::make('createdBy.name')->label('Asked for by')->placeholder('—')->toggleable(),
                TextColumn::make('created_at')->label('Drafted')->dateTime('d M Y, H:i', timezone: TenantContext::timezone())->sortable(),
            ])
            ->filters([
                SelectFilter::make('kind')->label('About')->options(AnalysisKind::class),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => self::workspaceLabel())
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                TernaryFilter::make('checked_at')->label('Checked')->nullable(),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->emptyStateDescription('Ask for one from an SEO project, Cost per lead, a social account or a custom report.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAnalysisNotes::route('/'),
            'view' => ViewAnalysisNote::route('/{record}'),
        ];
    }

    private static function workspaceLabel(): string
    {
        return TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace';
    }
}
