<?php

namespace App\Filament\Resources\OutboundDeliveries\Tables;

use App\Enums\ConversionResult;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Outbound\DeliveryProcessor;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class OutboundDeliveriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('lead.reference')->label('Lead')->searchable(),
                TextColumn::make('target')->badge(),
                TextColumn::make('event'),
                TextColumn::make('status')->badge(),
                TextColumn::make('result')->label('Platform result')->badge()->placeholder('-')->tooltip(fn (OutboundDelivery $record): ?string => $record->result_detail)->toggleable(),
                TextColumn::make('attempts')->numeric()->sortable(),
                TextColumn::make('last_http_status')->label('HTTP')->placeholder('-'),
                TextColumn::make('last_error')->label('Last error')->limit(50)->placeholder('-')->toggleable(),
                TextColumn::make('next_attempt_at')->label('Next attempt')->since()->sortable()->placeholder('-'),
                TextColumn::make('created_at')->label('Queued')->dateTime('d M Y, H:i')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('target')->options(DeliveryTarget::class),
                SelectFilter::make('status')->options(DeliveryStatus::class)->multiple(),
                SelectFilter::make('result')->label('Platform result')->options(ConversionResult::class)->multiple(),
            ])
            ->recordActions([
                ViewAction::make(),
                self::retryAction(),
                self::cancelAction(),
            ])
            ->toolbarActions([
                BulkAction::make('retrySelected')
                    ->label('Retry selected')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->requiresConfirmation()
                    ->modalDescription('Deliveries already delivered or being sent are skipped, except conversions Google Ads refused: those are sent again.')
                    ->visible(fn (): bool => Gate::allows('retry', new OutboundDelivery))
                    ->action(function (Collection $records, DeliveryProcessor $processor): void {
                        $retried = $records
                            ->filter(fn (OutboundDelivery $delivery): bool => self::canRetry($delivery))
                            ->each(fn (OutboundDelivery $delivery) => $processor->retryNow($delivery, self::user()))
                            ->count();

                        Notification::make()->title("{$retried} deliveries queued for retry")->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function retryAction(): Action
    {
        return Action::make('retry')
            ->label('Retry now')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('The delivery is sent again within a minute. Its idempotency key is unchanged, so the receiving system cannot create a duplicate.')
            ->visible(fn (OutboundDelivery $record): bool => self::canRetry($record))
            ->action(function (OutboundDelivery $record, DeliveryProcessor $processor): void {
                abort_unless(self::canRetry($record), 403);

                $processor->retryNow($record, self::user());

                Notification::make()->title('Delivery queued for retry')->success()->send();
            });
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Cancel')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('No further attempts will be made. The lead stays in FynnHub.')
            ->visible(fn (OutboundDelivery $record): bool => $record->status->isDue() && Gate::allows('retry', $record))
            ->action(function (OutboundDelivery $record, DeliveryProcessor $processor): void {
                abort_unless($record->status->isDue() && Gate::allows('retry', $record), 403);

                $processor->cancel($record, self::user());

                Notification::make()->title('Delivery cancelled')->success()->send();
            });
    }

    /**
     * Anything not delivered and not in flight may be retried, and a
     * conversion the platform took but then refused.
     */
    public static function canRetry(OutboundDelivery $delivery): bool
    {
        return ($delivery->result === ConversionResult::Refused
            || in_array($delivery->status, [DeliveryStatus::Failed, DeliveryStatus::Rejected, DeliveryStatus::Retrying, DeliveryStatus::Pending, DeliveryStatus::Cancelled], true))
            && Gate::allows('retry', $delivery);
    }

    private static function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}
