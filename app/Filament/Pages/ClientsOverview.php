<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\Permission;
use App\Filament\Support\Months;
use App\Services\Reports\ClientOverviewReport;
use App\Services\Reports\DataFreshness;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Every client (or brand) side by side for a month: leads and LMS
 * progress, ad spend and cost per lead, delivery against promises, posts,
 * marketing messages and open requests.
 *
 * @property-read Schema $form
 */
class ClientsOverview extends Page
{
    protected string $view = 'filament.pages.clients-overview';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 0;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ViewReports->value);
    }

    public static function getNavigationLabel(): string
    {
        return self::workspaceLabel().'s overview';
    }

    public function getTitle(): string
    {
        return self::workspaceLabel().'s overview';
    }

    public function mount(): void
    {
        $this->form->fill(['month' => CarbonImmutable::now(TenantContext::timezone())->format('Y-m')]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('month')->options(fn (): array => Months::options(12, 0, TenantContext::timezone()))->required()->selectablePlaceholder(false)->live(),
                    ])
                    ->columns(4)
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
        $report = app(ClientOverviewReport::class);
        $month = $this->month();
        $modules = $report->modules();

        return [
            'rows' => $report->rows($month),
            'modules' => $modules,
            'month' => $month->format('F Y'),
            'label' => self::workspaceLabel(),
            'provenance' => app(DataFreshness::class)->describe(array_values(array_filter([
                DataSource::Leads,
                DataSource::LmsProgress,
                $modules['ads'] ? DataSource::AdSpend : null,
                $modules['delivery'] ? DataSource::ServiceDelivery : null,
                $modules['social'] ? DataSource::SocialPublishing : null,
                $modules['marketing'] ? DataSource::MarketingMessages : null,
                DataSource::ClientRequests,
            ]))),
        ];
    }

    private function month(): CarbonImmutable
    {
        $value = $this->filters['month'] ?? null;

        return Months::parse(is_string($value) ? $value : null, TenantContext::timezone());
    }

    private static function workspaceLabel(): string
    {
        return TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client';
    }
}
