<?php

namespace App\Filament\Resources\LeadImports\Pages;

use App\Enums\ImportStatus;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Support\DomainRules;
use App\Models\LeadImport;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Imports\ImportFields;
use App\Services\Imports\LeadImportManager;
use App\Services\Imports\SpreadsheetReader;
use App\Services\Reports\CsvExport;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * @property LeadImport $record
 */
class ViewLeadImport extends ViewRecord
{
    protected static string $resource = LeadImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->startAction(),
            $this->downloadFailedRowsAction(),
            $this->deleteAction(),
        ];
    }

    /**
     * Map the file's columns to FynnHub fields (pre-filled from the header
     * names) and start the import.
     */
    protected function startAction(): Action
    {
        return Action::make('start')
            ->label('Map columns and import')
            ->icon(Heroicon::OutlinedPlay)
            ->visible(fn (): bool => $this->record->status === ImportStatus::AwaitingMapping && Gate::allows('update', $this->record))
            ->modalHeading('Map the columns')
            ->modalDescription('Choose the column that holds each detail. A row needs a name and a valid mobile number or email.')
            ->modalWidth('3xl')
            ->fillForm(fn (): array => ['column_map' => (array) $this->record->column_map, 'consent_declared' => false])
            ->schema(fn (): array => [
                Section::make()
                    ->schema(collect(ImportFields::Fields)->map(fn (array $field, string $key): Select => Select::make("column_map.{$key}")
                        ->label($field[0])
                        ->options($this->columnOptions())
                        ->placeholder('Not in this file'))->values()->all())
                    ->columns(2),
                Toggle::make('consent_declared')
                    ->label('Everyone in this file agreed to be contacted about their enquiry')
                    ->helperText('Recorded as each person\'s consent, with the wording below. Leave off if you cannot confirm it; a consent column, if mapped, answers per row instead.')
                    ->live(),
                Textarea::make('consent_wording')
                    ->label('Consent wording they agreed to')
                    ->rows(2)
                    ->maxLength(2000)
                    ->required(fn (Get $get): bool => (bool) $get('consent_declared')),
            ])
            ->modalSubmitActionLabel('Start import')
            ->action(function (array $data, LeadImportManager $manager): void {
                abort_unless(Gate::allows('update', $this->record), 403);

                /** @var User $user */
                $user = Filament::auth()->user();

                DomainRules::attempt(fn () => $manager->start($this->record, (array) ($data['column_map'] ?? []), (bool) ($data['consent_declared'] ?? false), $data['consent_wording'] ?? null, $user));

                Notification::make()->title('Import started')->body('Rows appear below as they are processed.')->success()->send();

                $this->refreshFormData(['status', 'total_rows', 'created_rows', 'repeat_rows', 'already_imported_rows', 'failed_rows', 'column_map']);
            });
    }

    /**
     * The failed rows as uploaded, with the reason, to correct and upload
     * again. Recorded in the audit log: the file holds customer data.
     */
    protected function downloadFailedRowsAction(): Action
    {
        return Action::make('downloadFailedRows')
            ->label('Download failed rows')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->visible(fn (): bool => $this->record->failed_rows > 0 && Gate::allows('update', $this->record))
            ->action(function (LeadImportManager $manager, CsvExport $csv, AuditLogger $audit): StreamedResponse {
                abort_unless(Gate::allows('update', $this->record), 403);

                $audit->log('lead_import.failed_rows_downloaded', "Failed rows of import \"{$this->record->file_name}\" downloaded", $this->record);

                ['headers' => $headers, 'rows' => $rows] = $manager->failedRows($this->record);

                return $csv->download('failed-rows-import-'.$this->record->getKey().'.csv', $headers, $rows);
            });
    }

    protected function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('Deletes the import, its row results and the uploaded file. Leads already imported are kept.')
            ->visible(fn (): bool => ! in_array($this->record->status, [ImportStatus::Queued, ImportStatus::Processing], true) && Gate::allows('delete', $this->record))
            ->action(function (LeadImportManager $manager): void {
                abort_unless(Gate::allows('delete', $this->record), 403);

                DomainRules::attempt(fn () => $manager->discard($this->record));

                Notification::make()->title('Import deleted')->success()->send();

                $this->redirect(LeadImportResource::getUrl('index'));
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
            ->mapWithKeys(fn (string $header): array => [$header => filled($sample[$header] ?? null) ? "{$header} (e.g. ".self::mask((string) $sample[$header]).')' : $header])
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

    public static function mask(string $value): string
    {
        $value = mb_substr($value, 0, 30);
        $value = (string) preg_replace_callback('/\d{6,}/', fn (array $digits): string => substr($digits[0], 0, 2).str_repeat('*', strlen($digits[0]) - 4).substr($digits[0], -2), $value);

        return (string) preg_replace_callback('/([^\s@]{1,2})[^\s@]*@/', fn (array $local): string => $local[1].'***@', $value);
    }
}
