<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\ExperimentStatus;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Models\Website;
use App\Models\WebsiteExperiment;
use App\Models\WebsiteFunnel;
use App\Services\Platform\Entitlements;
use App\Services\Reports\DataFreshness;
use App\Services\Website\GoogleAnalyticsFigures;
use App\Services\Website\WebsiteAnalytics as Analytics;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * What visitors did on one website over a period: traffic and its sources,
 * landing pages, calls to action, forms and their abandonment, funnels and
 * experiments. Days follow the organization's timezone.
 *
 * @property-read Schema $form
 */
class WebsiteAnalytics extends Page
{
    protected string $view = 'filament.pages.website-analytics';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Website analytics';

    protected static ?string $slug = 'website-analytics';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::WebsiteAnalytics) && Gate::allows(Permission::ViewMarketing->value);
    }

    public function mount(): void
    {
        $today = $this->today();
        $requested = request()->integer('website');

        $this->form->fill([
            'website_id' => array_key_exists($requested, $this->websiteOptions()) ? $requested : array_key_first($this->websiteOptions()),
            'from' => $today->subDays(29)->toDateString(),
            'until' => $today->toDateString(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('website_id')->label('Website')->options(fn (): array => $this->websiteOptions())->live()->selectablePlaceholder(false),
                        DatePicker::make('from')->required()->live()->maxDate(fn (): string => $this->today()->toDateString()),
                        DatePicker::make('until')->required()->live()->maxDate(fn (): string => $this->today()->toDateString()),
                    ])
                    ->columns(3),
            ])
            ->statePath('filters');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $website = $this->website();

        if ($website === null) {
            return ['website' => null];
        }

        $analytics = app(Analytics::class);
        [$from, $until] = $this->period();
        $googleAnalytics = $this->googleAnalytics($website);

        return [
            'provenance' => app(DataFreshness::class)->describe($googleAnalytics === null ? [DataSource::Website] : [DataSource::Website, DataSource::GoogleAnalytics]),
            'website' => $website,
            'period' => $this->from()->format('d M Y').' – '.$this->until()->format('d M Y'),
            'totals' => $analytics->totals($website, $from, $until),
            'sources' => $analytics->sources($website, $from, $until),
            'landingPages' => $analytics->landingPages($website, $from, $until),
            'pages' => $analytics->pages($website, $from, $until),
            'callsToAction' => $analytics->callsToAction($website, $from, $until),
            'forms' => $analytics->forms($website, $from, $until),
            'devices' => $analytics->devices($website, $from, $until),
            'funnels' => $website->funnels()->orderBy('name')->get()->map(fn (WebsiteFunnel $funnel): array => ['name' => $funnel->name, 'steps' => $analytics->funnel($funnel, $from, $until)]),
            'googleAnalytics' => $googleAnalytics,
            'experiments' => $website->experiments()->where('status', '!=', ExperimentStatus::Draft)->latest('started_at')->get()
                ->map(fn (WebsiteExperiment $experiment): array => ['experiment' => $experiment, 'results' => $analytics->experiment($experiment)]),
            'minimum' => (int) config('fynnhub.website.experiment_min_visitors'),
            'significance' => (float) config('fynnhub.website.experiment_significance'),
        ];
    }

    /**
     * The figures imported from the website's GA4 property for the period's
     * days, when it is or was connected.
     *
     * @return array{property: ?string, imported_at: ?CarbonImmutable, last_error: ?string, totals: array<string, mixed>, channels: Collection<int, array<string, mixed>>, sources: Collection<int, array<string, mixed>>}|null
     */
    private function googleAnalytics(Website $website): ?array
    {
        if (! $website->importsGoogleAnalytics() && ! $website->googleAnalyticsDays()->exists()) {
            return null;
        }

        $figures = app(GoogleAnalyticsFigures::class);

        return [
            'property' => $website->importsGoogleAnalytics() ? trim(($website->ga4_property_name ?? '').' ('.$website->ga4_property_id.')') : null,
            'imported_at' => $website->ga4_imported_at === null ? null : CarbonImmutable::instance($website->ga4_imported_at)->setTimezone($this->timezone()),
            'last_error' => $website->ga4_last_error,
            'totals' => $figures->totals($website, $this->from(), $this->until()),
            'channels' => $figures->channels($website, $this->from(), $this->until()),
            'sources' => $figures->sources($website, $this->from(), $this->until()),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function websiteOptions(): array
    {
        return Website::query()->orderBy('name')->get(['id', 'name', 'domain'])
            ->mapWithKeys(fn (Website $website): array => [$website->getKey() => "{$website->name} ({$website->domain})"])
            ->all();
    }

    private function website(): ?Website
    {
        $id = (int) ($this->filters['website_id'] ?? 0);

        return array_key_exists($id, $this->websiteOptions()) ? Website::query()->find($id) : null;
    }

    /**
     * The period as UTC instants: from the start of the first local day to
     * the start of the day after the last.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(): array
    {
        return [$this->from()->startOfDay()->utc(), $this->until()->addDay()->startOfDay()->utc()];
    }

    private function from(): CarbonImmutable
    {
        return $this->date('from') ?? $this->today()->subDays(29);
    }

    private function until(): CarbonImmutable
    {
        $until = $this->date('until') ?? $this->today();

        return $until->lt($this->from()) ? $this->from() : $until;
    }

    private function date(string $key): ?CarbonImmutable
    {
        $value = $this->filters[$key] ?? null;

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? CarbonImmutable::parse(substr($value, 0, 10), $this->timezone()) : null;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone())->startOfDay();
    }

    private function timezone(): string
    {
        return TenantContext::organization()?->timezone ?? (string) config('app.timezone');
    }
}
