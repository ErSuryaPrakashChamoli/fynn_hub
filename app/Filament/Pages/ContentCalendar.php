<?php

namespace App\Filament\Pages;

use App\Enums\ContentStage;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ContentItems\ContentItemResource;
use App\Filament\Support\Months;
use App\Models\ContentItem;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * The editorial calendar: every content item on its planned publication
 * day, month by month, coloured by stage. Archived items are left out.
 *
 * @property-read Schema $form
 */
class ContentCalendar extends Page
{
    protected string $view = 'filament.pages.content-calendar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Content calendar';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return ContentItemResource::canAccess();
    }

    public function mount(): void
    {
        $this->form->fill(['month' => now()->format('Y-m')]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('month')->options(fn (): array => Months::options(6, 6))->required()->selectablePlaceholder(false)->live(),
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->placeholder('All')
                            ->live(),
                    ])
                    ->columns(['sm' => 2, 'lg' => 4]),
            ])
            ->statePath('filters');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $month = Months::parse(is_string($this->filters['month'] ?? null) ? $this->filters['month'] : null);
        $items = $this->items($month);
        $start = $month->startOfWeek(CarbonImmutable::MONDAY);
        $end = $month->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY);
        $weeks = [];

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $weeks[intdiv((int) $start->diffInDays($day), 7)][] = [
                'date' => $day,
                'inMonth' => $day->month === $month->month,
                'isToday' => $day->isToday(),
                'items' => $items->get($day->toDateString(), collect()),
            ];
        }

        return [
            'month' => $month->format('F Y'),
            'weeks' => $weeks,
            'unscheduled' => $this->unscheduled(),
            'stages' => ContentStage::cases(),
        ];
    }

    public function itemUrl(ContentItem $item): string
    {
        return ContentItemResource::getUrl('view', ['record' => $item]);
    }

    /**
     * @return Collection<string, Collection<int, ContentItem>>
     */
    private function items(CarbonImmutable $month): Collection
    {
        return $this->query()
            ->whereBetween('planned_publish_on', [$month->toDateString(), $month->endOfMonth()->toDateString()])
            ->orderBy('planned_publish_on')
            ->orderBy('title')
            ->get()
            ->groupBy(fn (ContentItem $item): string => $item->planned_publish_on->toDateString());
    }

    /**
     * Active items with no planned date yet.
     *
     * @return Collection<int, ContentItem>
     */
    private function unscheduled(): Collection
    {
        return $this->query()->whereNull('planned_publish_on')->whereIn('stage', ContentStage::active())->orderBy('title')->limit(50)->get();
    }

    /**
     * @return Builder<ContentItem>
     */
    private function query(): Builder
    {
        $workspaceId = $this->filters['workspace_id'] ?? null;

        return ContentItemResource::getEloquentQuery()
            ->with('workspace')
            ->where('stage', '!=', ContentStage::Archived)
            ->when(filled($workspaceId), fn ($query) => $query->where('workspace_id', (int) $workspaceId));
    }
}
