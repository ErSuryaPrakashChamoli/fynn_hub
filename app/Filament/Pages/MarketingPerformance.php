<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Services\Platform\Entitlements;
use App\Services\Reports\DataFreshness;
use App\Services\Reports\MarketingReport;
use App\Services\Reports\ReportFilters;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * What campaigns and workflows did in a period: messages sent and not
 * sent (and why), unsubscribes, and each campaign's and workflow's figures.
 *
 * @property-read Schema $form
 */
class MarketingPerformance extends Page
{
    protected string $view = 'filament.pages.marketing-performance';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelopeOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 7;

    protected static ?string $title = 'Campaigns and workflows';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::MarketingAutomation) && Gate::allows(Permission::ViewMarketing->value);
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        ...collect(Dashboard::filterFields())->take(2)->map(fn ($field) => $field->live())->all(),
                        Select::make('workspaceId')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->placeholder('All')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->live(),
                    ])
                    ->columns(['sm' => 2, 'lg' => 4])
                    ->extraAttributes(['class' => 'fi-report-filters']),
            ])
            ->statePath('filters');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')
                ->label('Print or save as PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->alpineClickHandler('window.print()'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $filters = ReportFilters::fromArray($this->filters);
        $workspaceId = $this->workspaceId();
        $report = app(MarketingReport::class);

        return [
            'totals' => $report->totals($filters, $workspaceId),
            'skipReasons' => $report->skipReasons($filters, $workspaceId),
            'campaigns' => $report->campaigns($filters, $workspaceId),
            'workflows' => $report->workflows($filters, $workspaceId),
            'range' => $filters->from->format('d M Y').' – '.$filters->until->format('d M Y'),
            'provenance' => app(DataFreshness::class)->describe([DataSource::MarketingMessages]),
        ];
    }

    private function workspaceId(): ?int
    {
        $id = (int) ($this->filters['workspaceId'] ?? 0);

        return array_key_exists($id, ClientRequestResource::workspaceOptions()) ? $id : null;
    }
}
