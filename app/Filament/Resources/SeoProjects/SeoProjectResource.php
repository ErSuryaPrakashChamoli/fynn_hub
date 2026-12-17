<?php

namespace App\Filament\Resources\SeoProjects;

use App\Enums\Feature;
use App\Enums\SeoAuditFrequency;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\SeoProjects\Pages\CreateSeoProject;
use App\Filament\Resources\SeoProjects\Pages\EditSeoProject;
use App\Filament\Resources\SeoProjects\Pages\ListSeoProjects;
use App\Filament\Resources\SeoProjects\Pages\ViewSeoProject;
use App\Filament\Resources\SeoProjects\RelationManagers\AuditsRelationManager;
use App\Filament\Resources\SeoProjects\RelationManagers\CompetitorsRelationManager;
use App\Filament\Resources\SeoProjects\RelationManagers\KeywordsRelationManager;
use App\Models\SeoProject;
use App\Rules\SafeOutboundUrl;
use App\Services\Platform\Entitlements;
use App\Services\Seo\RankChecks;
use App\Services\Seo\SeoRankingReport;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Each client's website for search: tracked keywords and their positions,
 * and site audits.
 */
class SeoProjectResource extends Resource
{
    protected static ?string $model = SeoProject::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'SEO';

    protected static ?string $modelLabel = 'SEO project';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Seo) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->required()
                    ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions()))
                    ->disabledOn('edit'),
                TextInput::make('name')->required()->maxLength(150),
                TextInput::make('start_url')
                    ->label('Website')
                    ->url()
                    ->required()
                    ->maxLength(500)
                    ->rule(new SafeOutboundUrl)
                    ->helperText('The home page, e.g. https://www.example.com/. Audits start here and stay on this domain.'),
                Select::make('audit_frequency')
                    ->label('Audit the site')
                    ->options(SeoAuditFrequency::class)
                    ->default(SeoAuditFrequency::Manual->value)
                    ->required()
                    ->helperText('A scheduled audit starts at night once the last one is that old.'),
                Toggle::make('is_active')->label('Active')->default(true)->visibleOn('edit'),
            ])
            ->columns(2);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('start_url')->label('Website')->url(fn (SeoProject $record): string => $record->start_url, shouldOpenInNewTab: true),
                        TextEntry::make('latestAudit.score')->label('Site score')->suffix(' / 100')->placeholder('No audit yet'),
                        TextEntry::make('latestAudit.finished_at')->label('Last audit')->since()->placeholder('—'),
                        TextEntry::make('audit_frequency')->label('Scheduled audits'),
                        TextEntry::make('bands')
                            ->label('Keyword positions')
                            ->columnSpanFull()
                            ->state(function (SeoProject $record): string {
                                $report = app(SeoRankingReport::class);
                                $bands = $report->bands($report->keywords($record));
                                $labels = [...array_map(fn (array $band): string => $band[0], SeoRankingReport::Bands), 'not_ranking' => 'Not ranking'];

                                return collect($bands)->map(fn (int $count, string $band): string => "{$labels[$band]}: {$count}")->implode(' · ');
                            }),
                    ])
                    ->columns(5),
                Section::make('Speed')
                    ->description('The home page through Google PageSpeed Insights.')
                    ->schema([
                        ViewEntry::make('speed')->hiddenLabel()->view('filament.infolists.seo-speed-checks'),
                    ])
                    ->collapsible(),
                Section::make('Daily position checks')
                    ->description('Each keyword looked up on Google once a day by the rank-check provider; competitors\' positions come from the same results.')
                    ->schema([
                        TextEntry::make('rank_location')
                            ->label('Checked in')
                            ->state(fn (SeoProject $record): ?string => $record->checksRankings() ? "{$record->rank_location} ({$record->rank_language})" : null)
                            ->placeholder('Off: positions come from imports'),
                        TextEntry::make('rank_checked_at')
                            ->label('Last checked')
                            ->state(fn (SeoProject $record): mixed => $record->keywords()->max('rank_checked_at'))
                            ->since()
                            ->placeholder('Not yet'),
                        TextEntry::make('rank_last_error')->label('Last problem')->color('danger')->placeholder('None')->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->collapsible()
                    ->visible(fn (SeoProject $record): bool => $record->checksRankings() || app(RankChecks::class)->isAvailable()),
                Section::make('Search Console')
                    ->description('Google Search clicks and impressions from the project\'s Search Console property.')
                    ->schema([
                        ViewEntry::make('searchConsole')->hiddenLabel()->view('filament.infolists.seo-search-console'),
                    ])
                    ->collapsible(),
                Section::make('Keyword groups')
                    ->schema([
                        ViewEntry::make('groups')->hiddenLabel()->view('filament.infolists.seo-keyword-groups'),
                    ])
                    ->collapsible(),
                Section::make('Competitors')
                    ->description('Positions on this site\'s tracked keywords, from rank tracker exports of each domain.')
                    ->schema([
                        ViewEntry::make('competition')->hiddenLabel()->view('filament.infolists.seo-competition'),
                    ])
                    ->collapsible(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'latestAudit'])->withCount('keywords'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (SeoProject $record): string => $record->domain),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('keywords_count')->label('Keywords')->numeric(),
                TextColumn::make('latestAudit.score')->label('Site score')->suffix(' / 100')->placeholder('—')
                    ->color(fn (SeoProject $record): ?string => match (true) {
                        $record->latestAudit?->score === null => null,
                        $record->latestAudit->score >= 80 => 'success',
                        $record->latestAudit->score >= 50 => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('latestAudit.finished_at')->label('Last audit')->since()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            'keywords' => KeywordsRelationManager::class,
            'audits' => AuditsRelationManager::class,
            'competitors' => CompetitorsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSeoProjects::route('/'),
            'create' => CreateSeoProject::route('/create'),
            'view' => ViewSeoProject::route('/{record}'),
            'edit' => EditSeoProject::route('/{record}/edit'),
        ];
    }
}
