<?php

namespace App\Filament\Pages;

use App\Enums\LeadChannel;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\LeadSource;
use App\Models\LmsEmployee;
use App\Models\LoanProduct;
use App\Models\MarketingCampaign;
use App\Support\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * The FynnHub dashboard. Its filters (date range, source, product, client,
 * campaign, platform, team) apply to every lead widget; integration widgets
 * always show the current state.
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    public function getSubheading(): string
    {
        return 'Welcome back, '.Filament::getUserName(Filament::auth()->user()).'. Here is where your leads stand.';
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema(self::filterFields())
                    ->columns(['sm' => 2, 'lg' => 4]),
            ]);
    }

    /**
     * The date range, source, product, client, campaign, platform and team
     * filters, shared with the Reports, Lead quality and Attribution pages.
     * The client filter shows only when the member can see more than one
     * client (or brand), the campaign filter when they can see a
     * cross-channel campaign, and the team filter once the LMS has named a
     * team.
     *
     * @return list<DatePicker|Select>
     */
    public static function filterFields(): array
    {
        return [
            DatePicker::make('startDate')
                ->label('From')
                ->default(now()->subDays(29)->toDateString())
                ->maxDate(fn (Get $get) => $get('endDate') ?: now()),
            DatePicker::make('endDate')
                ->label('To')
                ->default(now()->toDateString())
                ->maxDate(now()),
            Select::make('sourceId')
                ->label('Source')
                ->placeholder('All sources')
                ->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all()),
            Select::make('productId')
                ->label('Loan product')
                ->placeholder('All products')
                ->options(fn (): array => LoanProduct::query()->orderBy('sort_order')->pluck('name', 'id')->all()),
            Select::make('workspaceId')
                ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                ->placeholder('All')
                ->options(fn (): array => ClientRequestResource::workspaceOptions())
                ->visible(fn (): bool => count(ClientRequestResource::workspaceOptions()) > 1),
            Select::make('campaignId')
                ->label('Campaign')
                ->placeholder('All campaigns')
                ->options(fn (): array => self::campaignOptions())
                ->visible(fn (): bool => self::campaignOptions() !== []),
            Select::make('channel')
                ->label('Platform')
                ->placeholder('All platforms')
                ->options(LeadChannel::class),
            Select::make('team')
                ->label('Team')
                ->placeholder('All teams')
                ->options(fn (): array => self::teamOptions())
                ->visible(fn (): bool => self::teamOptions() !== []),
        ];
    }

    /**
     * Cross-channel campaigns the member can see, with their client.
     *
     * @return array<int, string>
     */
    public static function campaignOptions(): array
    {
        return MarketingCampaign::query()
            ->with('workspace:id,name')
            ->orderBy('name')
            ->get(['id', 'workspace_id', 'name'])
            ->mapWithKeys(fn (MarketingCampaign $campaign): array => [$campaign->getKey() => $campaign->name.' ('.$campaign->workspace?->name.')'])
            ->all();
    }

    /**
     * The teams the LMS has listed employees in, each once whatever its
     * case.
     *
     * @return array<string, string>
     */
    public static function teamOptions(): array
    {
        return LmsEmployee::query()
            ->whereNotNull('team')
            ->distinct()
            ->orderBy('team')
            ->pluck('team')
            ->unique(fn (string $team): string => mb_strtolower($team))
            ->mapWithKeys(fn (string $team): array => [$team => $team])
            ->all();
    }

    /**
     * @return int|array<string, ?int>
     */
    public function getColumns(): int|array
    {
        return ['lg' => 2];
    }
}
