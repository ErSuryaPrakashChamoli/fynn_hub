<?php

namespace App\Filament\Resources\ServiceAgreements\Pages;

use App\Enums\AgreementStatus;
use App\Filament\Resources\ServiceAgreements\ServiceAgreementResource;
use App\Filament\Support\Months;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Services\Delivery\DeliveryPlanner;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * @property ServiceAgreement $record
 */
class ViewServiceAgreement extends ViewRecord
{
    protected static string $resource = ServiceAgreementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('planMonth')
                ->label('Plan a month')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => $this->record->status === AgreementStatus::Active)
                ->modalDescription('Adds the deliverables the month is still missing. Existing and cancelled ones are kept.')
                ->schema([
                    Select::make('month')->options(fn (): array => Months::options(2, 2))->default(now()->format('Y-m'))->required(),
                ])
                ->action(function (array $data): void {
                    $user = Auth::user();
                    $created = app(DeliveryPlanner::class)->planMonth($this->record, Months::parse($data['month']), $user instanceof User ? $user : null);
                    Notification::make()->title($created > 0 ? "{$created} deliverables planned" : 'Nothing to add: the month is already planned')->success()->send();
                }),
            Action::make('end')
                ->label('End agreement')
                ->icon(Heroicon::OutlinedStopCircle)
                ->color('danger')
                ->authorize('update')
                ->visible(fn (): bool => $this->record->status !== AgreementStatus::Ended)
                ->schema([
                    DatePicker::make('ends_on')->label('Last day')->default(now())->required()->afterOrEqual(fn (): string => $this->record->starts_on->toDateString()),
                ])
                ->modalDescription('No more deliverables are planned after the last day. Delivered work and history stay.')
                ->action(function (array $data): void {
                    $this->record->update(['status' => AgreementStatus::Ended, 'ends_on' => $data['ends_on']]);
                    Notification::make()->title('Agreement ended')->success()->send();
                }),
            EditAction::make(),
        ];
    }
}
