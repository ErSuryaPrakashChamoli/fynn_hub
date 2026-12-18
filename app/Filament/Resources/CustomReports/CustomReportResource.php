<?php

namespace App\Filament\Resources\CustomReports;

use App\Enums\LeadChannel;
use App\Enums\ReportDimension;
use App\Enums\ReportMetric;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\CustomReports\Pages\CreateCustomReport;
use App\Filament\Resources\CustomReports\Pages\EditCustomReport;
use App\Filament\Resources\CustomReports\Pages\ListCustomReports;
use App\Filament\Resources\CustomReports\Pages\ViewCustomReport;
use App\Models\CustomReport;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\MarketingCampaign;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Reports staff build themselves: the leads grouped by one or two
 * dimensions (source, product, platform, client, LMS employee or team,
 * day, week or month received) with the metrics chosen from a fixed list,
 * narrowed with the dashboard's filters. Each member sees only the leads
 * of the clients they may see; a report can be exported, printed and
 * scheduled.
 */
class CustomReportResource extends Resource
{
    protected static ?string $model = CustomReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 97;

    protected static ?string $navigationLabel = 'Custom reports';

    protected static ?string $modelLabel = 'custom report';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextInput::make('name')->required()->maxLength(120),
                        Select::make('dimension')
                            ->label('Group by')
                            ->options(ReportDimension::class)
                            ->default(ReportDimension::Source->value)
                            ->required()
                            ->live(),
                        Select::make('second_dimension')
                            ->label('Then by')
                            ->placeholder('Nothing else')
                            ->options(fn (Get $get): array => self::secondDimensionOptions($get('dimension'))),
                        CheckboxList::make('metrics')
                            ->label('Show')
                            ->options(ReportMetric::class)
                            ->default([ReportMetric::Leads->value])
                            ->required()
                            ->columns(3)
                            ->columnSpanFull()
                            ->helperText('Rates are a share of each row\'s leads. The employee and team are those the LMS has the lead with now.'),
                    ])
                    ->columns(3),
                Section::make('Which leads')
                    ->description('Every lead the member opening the report may see, unless narrowed here. The dates are chosen when the report is opened or sent.')
                    ->schema(collect(Dashboard::filterFields())->slice(2)->values()->all())
                    ->statePath('filters')
                    ->columns(3),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(fn (ViewCustomReport $livewire): string => $livewire->rangeLabel())
                    ->description(fn (CustomReport $record): string => self::describeFilters($record))
                    ->schema([
                        ViewEntry::make('result')->hiddenLabel()->view('filament.infolists.custom-report-table'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('creator')->withCount('schedules'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable()
                    ->description(fn (CustomReport $record): string => self::describeFilters($record)),
                TextColumn::make('dimension')->label('Grouped by')
                    ->formatStateUsing(fn (CustomReport $record): string => implode(', then ', array_map(fn (ReportDimension $dimension): string => $dimension->getLabel(), $record->dimensionList()))),
                TextColumn::make('metrics')->label('Shows')
                    ->formatStateUsing(fn (CustomReport $record): string => implode(', ', array_map(fn (ReportMetric $metric): string => $metric->getLabel(), $record->metricList())))
                    ->wrap(),
                TextColumn::make('schedules_count')->label('Schedules')->numeric(),
                TextColumn::make('creator.name')->label('Built by')->placeholder('—')->toggleable(),
                TextColumn::make('updated_at')->label('Changed')->dateTime('d M Y, H:i')->sortable()->toggleable(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * Dimensions to group by within the first: any other one, and no
     * second time dimension under a time dimension.
     *
     * @return array<string, string>
     */
    public static function secondDimensionOptions(mixed $first): array
    {
        $first = self::dimension($first);

        return collect(ReportDimension::cases())
            ->reject(fn (ReportDimension $dimension): bool => $dimension === $first || ($first?->isTime() === true && $dimension->isTime()))
            ->mapWithKeys(fn (ReportDimension $dimension): array => [$dimension->value => $dimension->getLabel()])
            ->all();
    }

    /**
     * The leads a report is narrowed to, in words; names the member may
     * not see are not shown.
     */
    public static function describeFilters(CustomReport $report): string
    {
        $filters = $report->reportFilters();
        $visible = TenantContext::workspaceIds();
        $name = fn (?string $name): string => $name ?? 'not available';
        $parts = array_filter([
            $filters->sourceId === null ? null : 'Source: '.$name(LeadSource::query()->whereKey($filters->sourceId)->value('name')),
            $filters->productId === null ? null : 'Loan product: '.$name(LoanProduct::query()->whereKey($filters->productId)->value('name')),
            $filters->workspaceId === null ? null : (TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace').': '.$name(Workspace::query()->whereKey($filters->workspaceId)->when($visible !== null, fn (Builder $query) => $query->whereKey($visible))->value('name')),
            $filters->campaignId === null ? null : 'Campaign: '.$name(MarketingCampaign::query()->whereKey($filters->campaignId)->value('name')),
            $filters->channel === null ? null : 'Platform: '.LeadChannel::from($filters->channel)->getLabel(),
            $filters->team === null ? null : 'Team: '.$filters->team,
        ]);

        return $parts === [] ? 'All leads' : implode(' · ', $parts);
    }

    /**
     * The form's answers as stored: the metrics in their standard order
     * and only the filters that are set. The form has already refused a
     * second dimension that repeats the first.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalise(array $data): array
    {
        $first = self::dimension($data['dimension'] ?? null);
        $second = self::dimension($data['second_dimension'] ?? null);
        $metrics = array_map(fn (mixed $metric): string => $metric instanceof ReportMetric ? $metric->value : (string) $metric, (array) ($data['metrics'] ?? []));
        $filters = array_map(fn (mixed $value): mixed => $value instanceof BackedEnum ? $value->value : $value, array_intersect_key((array) ($data['filters'] ?? []), array_flip(CustomReport::FilterKeys)));

        return [
            'name' => trim((string) $data['name']),
            'dimension' => $first?->value,
            'second_dimension' => $second?->value,
            'metrics' => array_values(array_map(fn (ReportMetric $metric): string => $metric->value, array_filter(ReportMetric::cases(), fn (ReportMetric $metric): bool => in_array($metric->value, $metrics, true)))),
            'filters' => array_filter($filters, fn (mixed $value): bool => filled($value)),
        ];
    }

    public static function dimension(mixed $value): ?ReportDimension
    {
        return $value instanceof ReportDimension ? $value : ReportDimension::tryFrom((string) $value);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomReports::route('/'),
            'create' => CreateCustomReport::route('/create'),
            'view' => ViewCustomReport::route('/{record}'),
            'edit' => EditCustomReport::route('/{record}/edit'),
        ];
    }
}
