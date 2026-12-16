<?php

namespace App\Filament\Resources\ClientReports;

use App\Enums\ClientReportStatus;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\ClientReports\Pages\ListClientReports;
use App\Filament\Resources\ClientReports\Pages\ViewClientReport;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\ClientReport;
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
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Monthly client reports: the team prepares one per client and month,
 * writes its summary (an AI draft may start it) and publishes it; client
 * users read the published reports of their workspaces.
 */
class ClientReportResource extends Resource
{
    protected static ?string $model = ClientReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Clients';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Monthly reports';

    protected static ?string $modelLabel = 'monthly report';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::ClientWorkspaces) && parent::canAccess();
    }

    /**
     * Client users see only published reports (of their own workspaces,
     * through the workspace scope).
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('workspace');

        return self::isTeamMember() ? $query : $query->where('status', ClientReportStatus::Published);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('workspace.name')->label(fn (): string => self::workspaceLabel()),
                        TextEntry::make('month')->date('F Y'),
                        TextEntry::make('status')->badge()->visible(fn (): bool => self::isTeamMember()),
                        TextEntry::make('figures_at')->label('Figures as of')->dateTime('d M Y, H:i'),
                        TextEntry::make('published_at')->label('Published')->dateTime('d M Y')->placeholder('Not yet'),
                        TextEntry::make('publishedBy.name')->label('Published by')->placeholder('—')->visible(fn (): bool => self::isTeamMember()),
                    ])
                    ->columns(6)
                    ->columnSpanFull(),
                Section::make('Summary')
                    ->schema([
                        TextEntry::make('summary')
                            ->hiddenLabel()
                            ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(nl2br(e($state))))
                            ->placeholder('Not written yet.'),
                    ])
                    ->columnSpanFull(),
                Section::make('Figures')
                    ->description('Taken from the records when the report was prepared or last refreshed.')
                    ->schema([
                        ViewEntry::make('figures')->hiddenLabel()->view('filament.infolists.client-report-figures'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('month', 'desc')
            ->columns([
                TextColumn::make('month')->date('F Y')->sortable(),
                TextColumn::make('workspace.name')
                    ->label(fn (): string => self::workspaceLabel())
                    ->searchable(),
                TextColumn::make('status')->badge()->visible(fn (): bool => self::isTeamMember()),
                TextColumn::make('published_at')->label('Published')->date('d M Y')->placeholder('—')->sortable(),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => self::workspaceLabel())
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('status')
                    ->options(ClientReportStatus::class)
                    ->visible(fn (): bool => self::isTeamMember()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function workspaceLabel(): string
    {
        return TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace';
    }

    private static function isTeamMember(): bool
    {
        return Auth::user()?->hasPermission(Permission::ViewClients) === true;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClientReports::route('/'),
            'view' => ViewClientReport::route('/{record}'),
        ];
    }
}
