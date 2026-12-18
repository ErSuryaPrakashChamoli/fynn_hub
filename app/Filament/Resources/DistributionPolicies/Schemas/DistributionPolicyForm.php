<?php

namespace App\Filament\Resources\DistributionPolicies\Schemas;

use App\Enums\DistributionStrategy;
use App\Models\DistributionDecision;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\MarketingCampaign;
use App\Models\Workspace;
use App\Services\Distribution\Factors\FactorRegistry;
use App\Services\Distribution\Factors\PerformanceFactor;
use App\Support\Tenancy\TenantContext;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * Field rules here guide the user; PolicyManager validates again on save
 * (weights add up to exactly 100, conditions belong to the organization).
 */
class DistributionPolicyForm
{
    public const string TimePattern = '/^([01]\d|2[0-3]):([0-5]\d)$/';

    public const array Days = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    public static function configure(Schema $schema): Schema
    {
        $ownWindow = fn (Get $get): bool => blank($get('conditions.schedule.hours'));

        return $schema
            ->components([
                Section::make('Policy')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->required()->maxLength(255),
                        TextInput::make('priority')
                            ->integer()
                            ->minValue(0)
                            ->default(100)
                            ->required()
                            ->helperText('Lower numbers are checked first; the first matching active policy routes the lead.'),
                        Textarea::make('description')->rows(2)->maxLength(1000)->columnSpanFull(),
                        Toggle::make('is_active')->label('Active')->default(false),
                    ]),
                Section::make('Routing')
                    ->columns(2)
                    ->schema([
                        Select::make('strategy')
                            ->options(collect(DistributionStrategy::forPolicies())->mapWithKeys(fn (DistributionStrategy $strategy): array => [$strategy->value => $strategy->getLabel()])->all())
                            ->required()
                            ->live()
                            ->helperText(fn (Get $get): ?string => self::strategyOf($get('strategy'))?->getDescription()),
                        Select::make('fallback_strategy')
                            ->label('Fallback')
                            ->options(collect(DistributionStrategy::fallbacks())->mapWithKeys(fn (DistributionStrategy $strategy): array => [$strategy->value => $strategy->getLabel()])->all())
                            ->default(DistributionStrategy::LmsDirect->value)
                            ->required()
                            ->live()
                            ->helperText('Used when the main strategy cannot route the lead. If that fails too, the LMS assigns by its own rules.'),
                        TextInput::make('settings.max_attempts')
                            ->label('Employees to try per strategy')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(10)
                            ->default(3)
                            ->helperText('How many employees the LMS may refuse before the next strategy runs.')
                            ->visible(fn (Get $get): bool => self::uses($get, fn (DistributionStrategy $strategy): bool => $strategy->choosesEmployee())),
                        TagsInput::make('settings.teams')
                            ->label('Teams')
                            ->placeholder('Every team')
                            ->suggestions(fn (): array => self::knownTeams())
                            ->helperText('Only employees the LMS lists in these teams are chosen, by the team name the LMS gives (case does not matter). The LMS still decides who is eligible. When none of them is free, the fallback runs. Leave empty for every eligible employee.')
                            ->visible(fn (Get $get): bool => self::uses($get, fn (DistributionStrategy $strategy): bool => $strategy->choosesEmployee()))
                            ->columnSpanFull(),
                    ]),
                Section::make('Performance weights')
                    ->description('S = Σ(weight × factor) / 100; A = max(S, S min)^γ × free capacity × ramp-up; chance = A / ΣA.')
                    ->columns(2)
                    ->visible(fn (Get $get): bool => self::uses($get, fn (DistributionStrategy $strategy): bool => $strategy === DistributionStrategy::Weighted))
                    ->schema([
                        ...collect(app(FactorRegistry::class)->all())->map(fn (PerformanceFactor $factor): TextInput => TextInput::make('settings.weights.'.$factor->key())
                            ->label($factor->label())
                            ->helperText($factor->description())
                            ->integer()
                            ->minValue(0)
                            ->maxValue(100)
                            ->suffix('%')
                            ->live(onBlur: true))->values()->all(),
                        Text::make(fn (Get $get): string => 'Total: '.self::weightTotal($get).'% (must be exactly 100%)')
                            ->color(fn (Get $get): string => self::weightTotal($get) === 100 ? 'success' : 'danger')
                            ->columnSpanFull(),
                        TextInput::make('settings.minimum_score')->label('S min (score floor)')->numeric()->minValue(0)->maxValue(100)->default(10),
                        TextInput::make('settings.gamma')->label('γ (selectivity)')->numeric()->minValue(0.1)->maxValue(5)->default(1)
                            ->helperText('Above 1 favours top performers more; below 1 spreads leads more evenly.'),
                        TextInput::make('settings.ramp_days')->label('Ramp-up days for new joiners')->integer()->minValue(0)->maxValue(365)->default(30),
                        TextInput::make('settings.ramp_floor')->label('Ramp-up floor')->numeric()->minValue(0)->maxValue(1)->default(0.25),
                        TextInput::make('settings.lookback_days')->label('Performance look-back (days)')->integer()->minValue(7)->maxValue(365)->default(90),
                        TextInput::make('settings.minimum_sample')->label('Leads needed before rates count')->integer()->minValue(1)->maxValue(1000)->default(5)
                            ->helperText('With fewer leads in the look-back, an employee\'s rates count as 50%.'),
                    ]),
                Section::make('Pool')
                    ->columns(2)
                    ->visible(fn (Get $get): bool => self::uses($get, fn (DistributionStrategy $strategy): bool => $strategy->isPool()))
                    ->schema([
                        TextInput::make('settings.claim_window_minutes')->label('Claim window (minutes)')->integer()->minValue(1)->maxValue(1440)->default(15)
                            ->helperText('For the odd-hour pool, the shortest window when the release time is close.'),
                        TextInput::make('settings.release_at')
                            ->label('Release unclaimed odd-hour leads at')
                            ->placeholder('09:30')
                            ->regex(self::TimePattern)
                            ->default(fn (): string => TenantContext::organization()?->workingHours()['from'] ?? '09:30')
                            ->helperText('On the next working day. Working days and holidays are set in Organization settings.')
                            ->visible(fn (Get $get): bool => self::strategyOf($get('strategy')) === DistributionStrategy::OddHourPool),
                        TextInput::make('settings.daily_claim_limit')->label('Claims per employee per day')->integer()->minValue(1)->maxValue(500)->placeholder('No limit'),
                        TextInput::make('settings.max_pending_claims')->label('Claims waiting for the LMS per employee')->integer()->minValue(1)->maxValue(100)->default(3),
                    ]),
                Section::make('Applies to')
                    ->description('Leave a condition empty to match every lead.')
                    ->columns(2)
                    ->schema([
                        Select::make('conditions.source_codes')
                            ->label('Sources')
                            ->multiple()
                            ->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'code')->all()),
                        Select::make('conditions.product_ids')
                            ->label('Products')
                            ->multiple()
                            ->options(fn (): array => LoanProduct::query()->orderBy('sort_order')->pluck('name', 'id')->all()),
                        Select::make('conditions.workspace_ids')
                            ->label('Workspaces')
                            ->multiple()
                            ->options(fn (): array => Workspace::query()->orderBy('name')->pluck('name', 'id')->all()),
                        Select::make('conditions.marketing_campaign_ids')
                            ->label('Campaigns')
                            ->multiple()
                            ->options(fn (): array => MarketingCampaign::query()->with('workspace:id,name')->orderBy('name')->get()
                                ->mapWithKeys(fn (MarketingCampaign $campaign): array => [$campaign->id => "{$campaign->name} ({$campaign->workspace?->name})"])
                                ->all())
                            ->helperText('The leads each campaign\'s report counts: from its linked ads, UTM campaigns and creator codes, received between its start and end dates.'),
                        Select::make('conditions.schedule.hours')
                            ->label('Working hours')
                            ->options(['during' => 'Only during working hours', 'outside' => 'Only outside working hours and on holidays'])
                            ->placeholder('Any time, or the days and times below')
                            ->live()
                            ->disabled(fn (): bool => TenantContext::organization()?->workingHours() === null)
                            ->helperText(fn (): string => self::workingHoursText())
                            ->columnSpanFull(),
                        CheckboxList::make('conditions.schedule.days')
                            ->label('Days')
                            ->options(self::Days)
                            ->columns(7)
                            ->columnSpanFull()
                            ->visible($ownWindow),
                        TextInput::make('conditions.schedule.from')->label('From')->placeholder('20:00')->regex(self::TimePattern)->visible($ownWindow),
                        TextInput::make('conditions.schedule.to')->label('Until')->placeholder('09:30')->regex(self::TimePattern)
                            ->helperText('In the organization\'s timezone. An end before the start runs past midnight.')
                            ->visible($ownWindow),
                        Select::make('conditions.schedule.holidays')
                            ->label('On holidays')
                            ->options(['include' => 'Applies all day', 'exclude' => 'Does not apply'])
                            ->placeholder('No special rule')
                            ->helperText('Holidays are set in Organization settings.')
                            ->visible($ownWindow),
                    ]),
            ]);
    }

    public static function strategyOf(mixed $value): ?DistributionStrategy
    {
        return $value instanceof DistributionStrategy ? $value : DistributionStrategy::tryFrom((string) $value);
    }

    /**
     * The organization's working hours, such as "Mon, Tue, Wed 09:30–18:30".
     */
    private static function workingHoursText(): string
    {
        $hours = TenantContext::organization()?->workingHours();

        return $hours === null
            ? 'Set the working hours in Organization settings to use them here.'
            : collect($hours['days'])->map(fn (int $day): string => self::Days[$day])->implode(', ')." {$hours['from']}–{$hours['to']}, as set in Organization settings. The policy follows them when they change.";
    }

    /**
     * Whether the main strategy or the fallback passes the test.
     *
     * @param  callable(DistributionStrategy): bool  $test
     */
    private static function uses(Get $get, callable $test): bool
    {
        foreach ([$get('strategy'), $get('fallback_strategy')] as $value) {
            $strategy = self::strategyOf($value);

            if ($strategy !== null && $test($strategy)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Teams the LMS named in recent decisions, offered as suggestions.
     *
     * @return list<string>
     */
    private static function knownTeams(): array
    {
        return DistributionDecision::query()
            ->whereNotNull('candidates')
            ->latest('id')
            ->limit(200)
            ->pluck('candidates')
            ->flatten(1)
            ->pluck('team')
            ->filter(fn (mixed $team): bool => is_string($team) && trim($team) !== '')
            ->unique(fn (string $team): string => mb_strtolower(trim($team)))
            ->sortBy(fn (string $team): string => mb_strtolower($team))
            ->values()
            ->all();
    }

    private static function weightTotal(Get $get): int
    {
        return (int) array_sum(array_map(intval(...), array_filter((array) $get('settings.weights'), is_numeric(...))));
    }
}
