<?php

namespace App\Filament\Resources\InboundMessages\Tables;

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Models\InboundMessage;
use App\Models\User;
use App\Services\Intake\InboundReplayer;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class InboundMessagesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('received_at')->label('Received')->dateTime('d M Y, H:i:s')->sortable(),
                TextColumn::make('channel')->badge(),
                TextColumn::make('source.name')->label('Source')->placeholder('-')->toggleable(),
                TextColumn::make('event')->placeholder('-')->toggleable(),
                TextColumn::make('external_id')->label('External ID')->searchable()->placeholder('-')->limit(30),
                TextColumn::make('status')->badge(),
                TextColumn::make('status_reason')->label('Reason')->limit(50)->placeholder('-')->toggleable(),
                TextColumn::make('response_status')->label('HTTP')->placeholder('-'),
                IconColumn::make('signature_valid')->label('Signed')->boolean()->toggleable(),
                TextColumn::make('lead.reference')->label('Lead')->placeholder('-'),
            ])
            ->defaultSort('received_at', 'desc')
            ->searchPlaceholder('External or idempotency ID')
            ->filters([
                SelectFilter::make('channel')->options(InboundChannel::class)->multiple(),
                SelectFilter::make('status')->options(InboundStatus::class)->multiple(),
                SelectFilter::make('lead_source_id')->label('Source')->relationship('source', 'name'),
            ])
            ->recordActions([
                ViewAction::make(),
                self::replayAction(),
            ]);
    }

    public static function replayAction(): Action
    {
        return Action::make('replay')
            ->label('Replay')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('The recorded request is processed again. Duplicates are detected, so a lead that was already created is not created twice. The replay is recorded in the audit log.')
            ->visible(fn (InboundMessage $record, InboundReplayer $replayer): bool => Gate::allows('replay', $record) && $replayer->canReplay($record))
            ->action(function (InboundMessage $record, InboundReplayer $replayer): void {
                abort_unless(Gate::allows('replay', $record) && $replayer->canReplay($record), 403);

                /** @var User $user */
                $user = Auth::user();
                $replayer->replay($record, $user);

                Notification::make()
                    ->title('Replay started')
                    ->body('Status now: '.$record->refresh()->status->getLabel())
                    ->success()
                    ->send();
            });
    }
}
