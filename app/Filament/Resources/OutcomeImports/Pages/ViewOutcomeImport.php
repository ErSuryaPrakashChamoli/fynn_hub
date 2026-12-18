<?php

namespace App\Filament\Resources\OutcomeImports\Pages;

use App\Enums\ImportStatus;
use App\Filament\Resources\LeadImports\Pages\ViewLeadImport;
use App\Filament\Resources\OutcomeImports\OutcomeImportResource;
use App\Filament\Support\DomainRules;
use App\Models\OutcomeImport;
use App\Models\User;
use App\Services\Imports\OutcomeFields;
use App\Services\Imports\OutcomeImportManager;
use App\Services\Imports\SpreadsheetReader;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * @property OutcomeImport $record
 */
class ViewOutcomeImport extends ViewRecord
{
    protected static string $resource = OutcomeImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->startAction(),
            $this->deleteAction(),
        ];
    }

    /**
     * Map the file's columns (pre-filled from the header names) and start
     * the import.
     */
    protected function startAction(): Action
    {
        return Action::make('start')
            ->label('Map columns and import')
            ->icon(Heroicon::OutlinedPlay)
            ->visible(fn (): bool => $this->record->status === ImportStatus::AwaitingMapping && Gate::allows('update', $this->record))
            ->modalHeading('Map the columns')
            ->modalDescription('A row needs the lead (its reference, or the customer\'s mobile number or email) and the step reached or the outcome. Steps a lead has already reached and outcomes it already has are left as they are. The amount is recorded with an approval or a disbursement.')
            ->modalWidth('3xl')
            ->fillForm(fn (): array => ['column_map' => (array) $this->record->column_map])
            ->schema(fn (): array => [
                Section::make()
                    ->schema(collect(OutcomeFields::Fields)->map(fn (array $field, string $key): Select => Select::make("column_map.{$key}")
                        ->label($field[0])
                        ->options($this->columnOptions())
                        ->placeholder('Not in this file'))->values()->all())
                    ->columns(2),
                Radio::make('column_map.date_order')
                    ->label('Dates written with numbers only (e.g. 03/04/2026) are')
                    ->options(['dmy' => 'Day first (3 April)', 'mdy' => 'Month first (March 4)'])
                    ->default('dmy')
                    ->inline(),
            ])
            ->modalSubmitActionLabel('Start import')
            ->action(function (array $data, OutcomeImportManager $manager): void {
                abort_unless(Gate::allows('update', $this->record), 403);

                /** @var User $user */
                $user = Filament::auth()->user();

                DomainRules::attempt(fn () => $manager->start($this->record, (array) ($data['column_map'] ?? []), $user));
                Notification::make()->title('Import started')->body('The results appear here when it has finished.')->success()->send();
                $this->record->refresh();
            });
    }

    protected function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('Deletes the import and the uploaded file. Progress it recorded stays on the leads.')
            ->visible(fn (): bool => ! in_array($this->record->status, [ImportStatus::Queued, ImportStatus::Processing], true) && Gate::allows('delete', $this->record))
            ->action(function (OutcomeImportManager $manager): void {
                abort_unless(Gate::allows('delete', $this->record), 403);

                /** @var User $user */
                $user = Filament::auth()->user();

                DomainRules::attempt(fn () => $manager->discard($this->record, $user));
                Notification::make()->title('Import deleted')->success()->send();
                $this->redirect(OutcomeImportResource::getUrl('index'));
            });
    }

    /**
     * Header => "Header (e.g. sample)" from the file's first data row, with
     * numbers and emails partly hidden.
     *
     * @return array<string, string>
     */
    private function columnOptions(): array
    {
        $sample = $this->firstRow();

        return collect((array) $this->record->headers)
            ->mapWithKeys(fn (string $header): array => [$header => filled($sample[$header] ?? null) ? "{$header} (e.g. ".ViewLeadImport::mask((string) $sample[$header]).')' : $header])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function firstRow(): array
    {
        $disk = Storage::disk((string) config('fynnhub.imports.disk'));

        if ($this->record->file_path === null || ! $disk->exists($this->record->file_path)) {
            return [];
        }

        try {
            return app(SpreadsheetReader::class)->rows($disk->path($this->record->file_path), $this->record->format, (array) $this->record->headers)->current() ?? [];
        } catch (Throwable) {
            return [];
        }
    }
}
