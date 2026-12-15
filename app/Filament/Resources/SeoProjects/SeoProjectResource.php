<?php

namespace App\Filament\Resources\SeoProjects;

use App\Enums\Feature;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\SeoProjects\Pages\CreateSeoProject;
use App\Filament\Resources\SeoProjects\Pages\EditSeoProject;
use App\Filament\Resources\SeoProjects\Pages\ListSeoProjects;
use App\Filament\Resources\SeoProjects\Pages\ViewSeoProject;
use App\Filament\Resources\SeoProjects\RelationManagers\AuditsRelationManager;
use App\Filament\Resources\SeoProjects\RelationManagers\KeywordsRelationManager;
use App\Models\SeoProject;
use App\Rules\SafeOutboundUrl;
use App\Services\Platform\Entitlements;
use App\Services\Seo\SeoRankingReport;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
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
                    ->columns(4),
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
