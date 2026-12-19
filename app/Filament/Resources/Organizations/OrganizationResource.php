<?php

namespace App\Filament\Resources\Organizations;

use App\Enums\BillingInterval;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Organizations\Pages\ManageOrganizations;
use App\Filament\Support\DomainRules;
use App\Models\Organization;
use App\Models\User;
use App\Services\Platform\Entitlements;
use App\Services\Platform\SubscriptionManager;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Every organization on this installation with its subscription, for
 * platform administrators only (OrganizationPolicy::viewAny). It shows
 * counts, never an organization's own records; every change goes through
 * SubscriptionManager and lands in that organization's audit log.
 */
class OrganizationResource extends Resource
{
    protected static ?string $model = Organization::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 9;

    protected static ?string $navigationLabel = 'All organizations';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('subscription'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->description(fn (Organization $record): string => $record->slug),
                TextColumn::make('status')->badge()->tooltip(fn (Organization $record): ?string => $record->suspension_reason?->getLabel()),
                TextColumn::make('plan'),
                TextColumn::make('subscription.status')->label('Subscription')->badge()->placeholder('—'),
                TextColumn::make('until')
                    ->label('Until')
                    ->state(fn (Organization $record): ?string => self::until($record))
                    ->description(fn (Organization $record): ?string => match (true) {
                        $record->subscription?->cancel_at_period_end === true => 'Then it ends',
                        $record->subscription?->next_plan_at !== null => "{$record->subscription->next_plan->getLabel()} from ".$record->subscription->next_plan_at->setTimezone($record->timezone)->format('d M Y'),
                        $record->subscription?->next_plan !== null => "Then {$record->subscription->next_plan->getLabel()}",
                        default => $record->subscription?->billing_interval?->getLabel(),
                    })
                    ->placeholder('No end'),
                TextColumn::make('seats')->label('Members')->state(fn (Organization $record): string => self::used(app(Entitlements::class)->seatsUsed($record), $record->plan->limit('seats'))),
                TextColumn::make('leads')->label('Leads this month')->state(fn (Organization $record): string => self::used(app(Entitlements::class)->leadsThisMonth($record), $record->plan->limit('leads_per_month'))),
                TextColumn::make('created_at')->label('Since')->date('d M Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(OrganizationStatus::class),
                SelectFilter::make('plan')->options(Plan::class),
                SelectFilter::make('subscription')
                    ->options(SubscriptionStatus::class)
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] ?? null, fn (Builder $query, string $status): Builder => $query->whereRelation('subscription', 'status', $status))),
            ])
            ->recordActions([
                ActionGroup::make([
                    self::change('setPlan', 'Set plan', 'Plan set', fn (SubscriptionManager $manager, Organization $record, array $data) => $manager->activate($record, Plan::from($data['plan']), $data['billing_interval'] ?? null, self::user()))
                        ->modalDescription('The plan starts now, with a new period. A smaller plan can also wait for the renewal: its owners plan that on their Subscription page.')
                        ->schema([
                            Select::make('plan')
                                ->options(fn (): array => collect(Plan::cases())->reject(fn (Plan $plan): bool => $plan === Plan::Trial)->mapWithKeys(fn (Plan $plan): array => [$plan->value => $plan->getLabel()])->all())
                                ->default(fn (Organization $record): ?string => $record->plan === Plan::Trial ? null : $record->plan->value)
                                ->required(),
                            Select::make('billing_interval')
                                ->label('Paid')
                                ->options(BillingInterval::class)
                                ->placeholder('No end, managed by the platform')
                                ->helperText('Without one the subscription never lapses.'),
                        ]),
                    self::change('renew', 'Record payment', 'Subscription renewed', fn (SubscriptionManager $manager, Organization $record) => $manager->renew($record, self::user()))
                        ->visible(fn (Organization $record): bool => $record->subscription?->billing_interval !== null && $record->subscription->status !== SubscriptionStatus::Cancelled)
                        ->requiresConfirmation()
                        ->modalDescription('Only when the next period has been paid for. It follows the last one without a gap.'),
                    self::change('extendTrial', 'Extend trial', 'Trial extended', fn (SubscriptionManager $manager, Organization $record, array $data) => $manager->extendTrial($record, CarbonImmutable::parse($data['until'], $record->timezone)->endOfDay()->utc(), self::user()))
                        ->visible(fn (Organization $record): bool => $record->plan === Plan::Trial && $record->subscription?->status !== SubscriptionStatus::Cancelled)
                        ->schema([DatePicker::make('until')->label('Last day')->required()]),
                    self::change('reinstate', 'Lift suspension', 'Suspension lifted', fn (SubscriptionManager $manager, Organization $record) => $manager->reinstate($record, self::user()))
                        ->visible(fn (Organization $record): bool => ! $record->isActive() && $record->subscription?->status !== SubscriptionStatus::Cancelled)
                        ->requiresConfirmation(),
                    self::change('suspend', 'Suspend', 'Organization suspended', fn (SubscriptionManager $manager, Organization $record, array $data) => $manager->suspend($record, $data['reason'], self::user()))
                        ->color('danger')
                        ->visible(fn (Organization $record): bool => $record->isActive())
                        ->modalDescription('Its members cannot open it and its leads are not taken in until the suspension is lifted. Its data is kept.')
                        ->schema([Textarea::make('reason')->required()->maxLength(500)]),
                    self::change('cancel', 'End subscription', 'Subscription ended', fn (SubscriptionManager $manager, Organization $record, array $data) => $manager->cancelNow($record, $data['reason'], self::user()))
                        ->color('danger')
                        ->visible(fn (Organization $record): bool => $record->subscription?->status !== SubscriptionStatus::Cancelled)
                        ->modalDescription('It ends now and the organization is suspended. Its data is kept.')
                        ->schema([Textarea::make('reason')->required()->maxLength(500)]),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageOrganizations::route('/'),
        ];
    }

    /**
     * An action that changes the organization's subscription, or says why
     * it cannot.
     *
     * @param  Closure(SubscriptionManager, Organization, array<string, mixed>): mixed  $change
     */
    private static function change(string $name, string $label, string $done, Closure $change): Action
    {
        return Action::make($name)
            ->label($label)
            ->authorize(fn (): bool => self::canViewAny())
            ->action(function (Organization $record, array $data) use ($change, $done): void {
                DomainRules::attempt(fn () => $change(app(SubscriptionManager::class), $record, $data), 'Not changed');
                Notification::make()->title($done)->body($record->name)->success()->send();
            });
    }

    private static function until(Organization $record): ?string
    {
        return $record->subscription === null ? null : app(SubscriptionManager::class)->stageEnds($record, $record->subscription)?->setTimezone($record->timezone)->format('d M Y');
    }

    private static function used(int $count, ?int $limit): string
    {
        return number_format($count).($limit === null ? '' : ' of '.number_format($limit));
    }

    private static function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}
