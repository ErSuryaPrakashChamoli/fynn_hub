<?php

namespace App\Filament\Pages;

use App\Enums\AdPlatform;
use App\Enums\AnalysisKind;
use App\Enums\DataSource;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Support\AnalysisAction;
use App\Models\Workspace;
use App\Services\Ads\AdPerformanceReport;
use App\Services\Analysis\AnalysisFigures;
use App\Services\Analysis\AnalysisSources;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\Entitlements;
use App\Services\Reports\CsvExport;
use App\Services\Reports\DataFreshness;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Cost per lead and per qualified lead, campaign by campaign, for a period.
 *
 * @property-read Schema $form
 */
class AdPerformance extends Page
{
    protected string $view = 'filament.pages.ad-performance';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Cost per lead';

    protected static ?string $slug = 'cost-per-lead';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::PaidAds) && Gate::allows(Permission::ViewMarketing->value);
    }

    public function mount(): void
    {
        $today = $this->today();

        $this->form->fill(['from' => $today->startOfMonth()->toDateString(), 'until' => $today->toDateString()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        DatePicker::make('from')->required()->live()->maxDate(fn (): string => $this->today()->toDateString()),
                        DatePicker::make('until')->required()->live()->maxDate(fn (): string => $this->today()->toDateString()),
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->placeholder('All')
                            ->live(),
                        Select::make('platform')->options(AdPlatform::class)->placeholder('All')->live(),
                    ])
                    ->columns(['sm' => 2, 'lg' => 4]),
            ])
            ->statePath('filters');
    }

    protected function getHeaderActions(): array
    {
        return [
            AnalysisAction::make(
                AnalysisKind::Ads,
                fn (): AnalysisFigures => $this->figures(),
                'the client\'s name and these figures: the totals, the totals of as many days before, and each campaign\'s name, spend, clicks, leads and costs',
            ),
            Action::make('export')
                ->label('Export CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => Gate::allows(Permission::ExportReports->value))
                ->action(fn (): StreamedResponse => $this->export()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $campaigns = $this->campaigns();

        return [
            'provenance' => app(DataFreshness::class)->describe([DataSource::AdSpend, DataSource::Leads, DataSource::LmsProgress]),
            'campaigns' => $campaigns,
            'totals' => app(AdPerformanceReport::class)->totals($campaigns),
            'period' => $this->from()->format('d M Y').' – '.$this->until()->format('d M Y'),
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function campaigns(): Collection
    {
        return app(AdPerformanceReport::class)->campaigns($this->from(), $this->until(), $this->workspaceId(), $this->platform());
    }

    /**
     * One client's campaigns, to be analysed: the client chosen, or the
     * only one there is.
     *
     * @throws ValidationException
     */
    private function figures(): AnalysisFigures
    {
        $options = ClientRequestResource::workspaceOptions();
        $workspaceId = $this->workspaceId() ?? (count($options) === 1 ? array_key_first($options) : null);

        if ($workspaceId === null) {
            throw ValidationException::withMessages(['workspace_id' => 'Choose one client above first.']);
        }

        return app(AnalysisSources::class)->ads(Workspace::query()->findOrFail($workspaceId), $this->from(), $this->until(), $this->platform());
    }

    private function workspaceId(): ?int
    {
        $workspace = $this->filters['workspace_id'] ?? null;

        return filled($workspace) && array_key_exists((int) $workspace, ClientRequestResource::workspaceOptions()) ? (int) $workspace : null;
    }

    private function platform(): ?AdPlatform
    {
        $platform = $this->filters['platform'] ?? null;

        return $platform instanceof AdPlatform ? $platform : AdPlatform::tryFrom((string) $platform);
    }

    private function from(): CarbonImmutable
    {
        return $this->date('from') ?? $this->today()->startOfMonth();
    }

    private function until(): CarbonImmutable
    {
        $until = $this->date('until') ?? $this->today();

        return $until->lt($this->from()) ? $this->from() : $until;
    }

    private function date(string $key): ?CarbonImmutable
    {
        $value = $this->filters[$key] ?? null;

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? CarbonImmutable::parse(substr($value, 0, 10)) : null;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(TenantContext::organization()?->timezone ?? (string) config('app.timezone'))->startOfDay();
    }

    private function export(): StreamedResponse
    {
        abort_unless(Gate::allows(Permission::ExportReports->value), 403);

        app(AuditLogger::class)->log('report.exported', 'Exported report "cost per lead"', properties: ['report' => 'cost_per_lead', 'from' => $this->from()->toDateString(), 'until' => $this->until()->toDateString()]);

        return app(CsvExport::class)->download(
            'fynnhub-cost-per-lead-'.$this->from()->toDateString().'-'.$this->until()->toDateString().'.csv',
            ['Ad account', 'Platform', 'Campaign', 'Campaign ID', 'Currency', 'Spend', 'Impressions', 'Clicks', 'CTR %', 'CPC', 'Leads (platform)', 'Leads', 'Qualified', 'CPL', 'CPQL'],
            $this->campaigns()->map(fn (array $row): array => [
                $row['account'], $row['platform'], $row['campaign'], $row['campaign_id'], $row['currency'], $row['spend'], $row['impressions'], $row['clicks'],
                $row['ctr'], $row['cpc'], $row['reported_leads'], $row['leads'], $row['qualified'], $row['cpl'], $row['cpql'],
            ]),
        );
    }
}
