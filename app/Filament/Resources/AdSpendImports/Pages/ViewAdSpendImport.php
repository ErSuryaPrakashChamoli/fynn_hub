<?php

namespace App\Filament\Resources\AdSpendImports\Pages;

use App\Enums\ImportStatus;
use App\Filament\Resources\AdSpendImports\AdSpendImportResource;
use App\Filament\Support\DomainRules;
use App\Models\AdSpendImport;
use App\Models\User;
use App\Services\Ads\AdSpendFields;
use App\Services\Ads\AdSpendImportManager;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * @property AdSpendImport $record
 */
class ViewAdSpendImport extends ViewRecord
{
    protected static string $resource = AdSpendImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->startAction(),
        ];
    }

    /**
     * Map the export's columns (pre-filled from the header names) and start
     * the import.
     */
    protected function startAction(): Action
    {
        return Action::make('start')
            ->label('Map columns and import')
            ->icon(Heroicon::OutlinedPlay)
            ->visible(fn (): bool => $this->record->status === ImportStatus::AwaitingMapping && Gate::allows('update', $this->record))
            ->modalHeading('Map the columns')
            ->modalDescription('A row needs a day, a campaign (ID or name) and the amount spent. Days and campaigns already imported are replaced.')
            ->modalWidth('3xl')
            ->fillForm(fn (): array => ['column_map' => (array) $this->record->column_map])
            ->schema(fn (): array => [
                Section::make()
                    ->schema(collect(AdSpendFields::Fields)->map(fn (array $field, string $key): Select => Select::make("column_map.{$key}")
                        ->label($field[0])
                        ->options(array_combine((array) $this->record->headers, (array) $this->record->headers))
                        ->placeholder('Not in this file'))->values()->all())
                    ->columns(2),
                Radio::make('column_map.date_order')
                    ->label('Days written with numbers only (e.g. 03/04/2026) are')
                    ->options(['dmy' => 'Day first (3 April)', 'mdy' => 'Month first (March 4)'])
                    ->default('dmy')
                    ->inline(),
            ])
            ->modalSubmitActionLabel('Start import')
            ->action(function (array $data, AdSpendImportManager $manager): void {
                abort_unless(Gate::allows('update', $this->record), 403);

                /** @var User $user */
                $user = Filament::auth()->user();

                DomainRules::attempt(fn () => $manager->start($this->record, (array) ($data['column_map'] ?? []), $user));
                Notification::make()->title('Import started')->success()->send();
                $this->record->refresh();
            });
    }
}
