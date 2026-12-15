<?php

namespace App\Filament\Pages;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Filament\Support\DomainRules;
use App\Models\Membership;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\TimeTracker;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * What an hour of each member's time costs and how many hours a week they
 * can give: the basis of profitability and utilisation. A rate applies to
 * time logged after it is set; time logged earlier without a rate can be
 * given the current one.
 */
class TeamCosts extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.team-costs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 8;

    protected static ?string $title = 'Team costs and capacity';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Finance) && Gate::allows(Permission::ManageFinance->value);
    }

    public function table(Table $table): Table
    {
        $currency = BillingProfile::for(TenantContext::organization())->currency;

        return $table
            ->query(Membership::query()
                ->with('user')
                ->where('organization_id', TenantContext::id())
                ->where('is_active', true)
                ->whereNotIn('role', [UserRole::Client->value, UserRole::Employee->value]))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('user.name')->label('Member')->searchable(),
                TextColumn::make('role')->badge()->color('gray'),
                TextColumn::make('hourly_cost')->label('Cost per hour')->money($currency, locale: 'en_IN')->placeholder('Not set'),
                TextColumn::make('weekly_capacity_hours')
                    ->label('Hours a week')
                    ->formatStateUsing(fn (mixed $state): string => rtrim(rtrim((string) $state, '0'), '.'))
                    ->placeholder((string) TimeTracker::DefaultWeeklyHours.' (default)'),
                TextColumn::make('uncosted')
                    ->label('Time without a rate')
                    ->state(fn (Membership $record): ?string => ($minutes = (int) TimeEntry::query()->where('user_id', $record->user_id)->whereNull('hourly_cost')->sum('minutes')) > 0 ? TimeEntry::duration($minutes) : null)
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label('Set')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->fillForm(fn (Membership $record): array => ['hourly_cost' => $record->hourly_cost, 'weekly_capacity_hours' => $record->weekly_capacity_hours])
                    ->schema([
                        TextInput::make('hourly_cost')
                            ->label("Cost per hour ({$currency})")
                            ->helperText('Salary and overheads per working hour. Applies to time logged from now on.')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(99_999_999.99)
                            ->step(0.01),
                        TextInput::make('weekly_capacity_hours')
                            ->label('Hours a week')
                            ->helperText('Hours the member can give in a normal week. Empty means '.TimeTracker::DefaultWeeklyHours.'.')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(168)
                            ->step(0.5),
                    ])
                    ->action(function (Membership $record, array $data): void {
                        $record->update([
                            'hourly_cost' => filled($data['hourly_cost'] ?? null) ? $data['hourly_cost'] : null,
                            'weekly_capacity_hours' => filled($data['weekly_capacity_hours'] ?? null) ? $data['weekly_capacity_hours'] : null,
                        ]);
                        Notification::make()->title('Saved')->success()->send();
                    }),
                Action::make('costEarlier')
                    ->label('Cost earlier time')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->color('gray')
                    ->visible(fn (Membership $record): bool => $record->hourly_cost !== null && TimeEntry::query()->where('user_id', $record->user_id)->whereNull('hourly_cost')->exists())
                    ->requiresConfirmation()
                    ->modalDescription('Gives the member\'s time that was logged without a rate the rate they have now.')
                    ->action(function (Membership $record): void {
                        $user = Auth::user();
                        abort_unless($user instanceof User, 403);
                        $costed = DomainRules::attempt(fn (): int => app(TimeTracker::class)->costUncosted($record, $user));
                        Notification::make()->title("{$costed} time entries costed")->success()->send();
                    }),
            ])
            ->paginated(false);
    }
}
