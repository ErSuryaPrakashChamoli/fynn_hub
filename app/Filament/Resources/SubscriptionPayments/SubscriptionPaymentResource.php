<?php

namespace App\Filament\Resources\SubscriptionPayments;

use App\Enums\SubscriptionPaymentStatus;
use App\Filament\Resources\SubscriptionPayments\Pages\ListSubscriptionPayments;
use App\Filament\Support\DomainRules;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Payments\PaymentProviderException;
use App\Services\Payments\SubscriptionPayments;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Online payments for FLI from every organization, for platform
 * administrators only, and settling those that could not be applied.
 */
class SubscriptionPaymentResource extends Resource
{
    protected static ?string $model = SubscriptionPayment::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 11;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationBadge(): ?string
    {
        $waiting = SubscriptionPayment::query()->where('status', SubscriptionPaymentStatus::Attention)->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['organization', 'invoice']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Opened')->dateTime()->sortable(),
                TextColumn::make('organization.name')->label('Organization')->searchable(),
                TextColumn::make('plan')->description(fn (SubscriptionPayment $record): string => $record->billing_interval->getLabel().', '.mb_strtolower($record->purpose->getLabel())),
                TextColumn::make('amount')
                    ->money(fn (SubscriptionPayment $record): string => $record->currency)
                    ->description(fn (SubscriptionPayment $record): ?string => (float) $record->refunded_amount > 0 ? "{$record->currency} {$record->refunded_amount} returned" : null),
                TextColumn::make('status')->badge()->description(fn (SubscriptionPayment $record): ?string => $record->problem)->wrap(),
                TextColumn::make('paid_at')->label('Paid')->dateTime()->placeholder('-')->sortable(),
                TextColumn::make('invoice.number')->label('Invoice')->placeholder('-'),
                TextColumn::make('reference')->fontFamily('mono')->copyable()->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('provider_payment_id')->label('Provider\'s reference')->fontFamily('mono')->copyable()->searchable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(SubscriptionPaymentStatus::class),
            ])
            ->recordActions([
                self::action('check', 'Ask the provider', SubscriptionPaymentStatus::Open, 'The payment is up to date', function (SubscriptionPayments $payments, SubscriptionPayment $record): void {
                    $payments->check($record);
                }),
                self::action('apply', 'Apply', SubscriptionPaymentStatus::Attention, 'The payment is applied', function (SubscriptionPayments $payments, SubscriptionPayment $record): void {
                    $payments->apply($record, self::user());
                })
                    ->requiresConfirmation()
                    ->modalDescription('The subscription changes as it was paid for, and the payment is invoiced.'),
                self::action('handled', 'Settled by hand', SubscriptionPaymentStatus::Attention, 'The payment is settled', function (SubscriptionPayments $payments, SubscriptionPayment $record, array $data): void {
                    $payments->handled($record, $data['note'], self::user());
                })
                    ->color('gray')
                    ->modalDescription('Only after you returned the money, or changed the subscription and made the invoice yourself. Nothing else happens here.')
                    ->schema([Textarea::make('note')->label('What you did')->required()->maxLength(500)]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubscriptionPayments::route('/'),
        ];
    }

    /**
     * @param  Closure(SubscriptionPayments, SubscriptionPayment, array<string, mixed>): void  $settle
     */
    private static function action(string $name, string $label, SubscriptionPaymentStatus $while, string $done, Closure $settle): Action
    {
        return Action::make($name)
            ->label($label)
            ->visible(fn (SubscriptionPayment $record): bool => $record->status === $while)
            ->authorize(fn (SubscriptionPayment $record): bool => Gate::allows('update', $record))
            ->action(function (SubscriptionPayment $record, array $data) use ($settle, $done): void {
                try {
                    DomainRules::attempt(fn () => $settle(app(SubscriptionPayments::class), $record, $data), 'Not changed');
                    Notification::make()->title($done)->success()->send();
                } catch (PaymentProviderException $exception) {
                    Notification::make()->title('The provider did not answer')->body($exception->getMessage())->danger()->send();
                }
            });
    }

    private static function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}
