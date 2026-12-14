<?php

namespace App\Filament\Resources\Alerts\Tables;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Models\Alert;
use App\Models\User;
use App\Services\Monitoring\AlertManager;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class AlertsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('severity')->badge(),
                TextColumn::make('title')->wrap()->searchable(),
                TextColumn::make('integration')->badge()->placeholder('-'),
                TextColumn::make('status')->badge(),
                TextColumn::make('occurrences')->numeric()->sortable(),
                TextColumn::make('first_seen_at')->label('First seen')->since()->sortable(),
                TextColumn::make('last_seen_at')->label('Last seen')->since()->sortable(),
                TextColumn::make('acknowledgedBy.name')->label('Acknowledged by')->placeholder('-')->toggleable(),
            ])
            ->defaultSort('last_seen_at', 'desc')
            ->filters([
                SelectFilter::make('severity')->options(AlertSeverity::class),
                SelectFilter::make('integration')->options(Integration::class),
            ])
            ->recordActions([
                ViewAction::make(),
                self::acknowledgeAction(),
                self::resolveAction(),
            ]);
    }

    public static function acknowledgeAction(): Action
    {
        return Action::make('acknowledge')
            ->icon(Heroicon::OutlinedHandRaised)
            ->color('warning')
            ->visible(fn (Alert $record): bool => $record->status === AlertStatus::Open && Gate::allows('update', $record))
            ->action(function (Alert $record, AlertManager $alerts): void {
                abort_unless(Gate::allows('update', $record), 403);

                $alerts->acknowledge($record, self::user());

                Notification::make()->title('Alert acknowledged')->success()->send();
            });
    }

    public static function resolveAction(): Action
    {
        return Action::make('resolve')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Alert $record): bool => $record->status !== AlertStatus::Resolved && Gate::allows('update', $record))
            ->modalDescription('If the problem is still there, the next check opens the alert again.')
            ->schema([
                Textarea::make('note')->label('Resolution note')->maxLength(500),
            ])
            ->action(function (Alert $record, array $data, AlertManager $alerts): void {
                abort_unless(Gate::allows('update', $record), 403);

                $alerts->resolveManually($record, self::user(), filled($data['note'] ?? null) ? $data['note'] : null);

                Notification::make()->title('Alert resolved')->success()->send();
            });
    }

    private static function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}
