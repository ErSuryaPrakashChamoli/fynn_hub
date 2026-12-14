<?php

namespace App\Services\Imports;

use App\Enums\ImportRowStatus;
use App\Enums\ImportStatus;
use App\Jobs\ProcessLeadImport;
use App\Models\LeadImport;
use App\Models\LeadImportRow;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Intake\Adapters\SpreadsheetLeadAdapter;
use App\Services\Intake\LeadIntake;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Spreadsheet imports, in three steps: upload (the file is stored and its
 * headers read), mapping (columns to fields, consent declaration) and
 * processing (each row goes through the normal intake pipeline, in the
 * queue). Processing resumes after an interruption: every row's result is
 * recorded once, and rows without their own ID get one derived from the
 * file and row number, so no row is imported twice.
 */
class LeadImportManager
{
    public function __construct(
        private SpreadsheetReader $reader,
        private SpreadsheetLeadAdapter $adapter,
        private LeadIntake $intake,
        private AuditLogger $audit,
    ) {}

    /**
     * Register a stored upload. Refuses unreadable files and a file already
     * imported (or being imported) into the same source.
     *
     * @param  string  $path  path on the imports disk
     *
     * @throws ValidationException
     */
    public function prepare(string $path, string $originalName, LeadSource $source, ?int $workspaceId, User $user): LeadImport
    {
        $disk = Storage::disk((string) config('fynnhub.imports.disk'));
        $format = SpreadsheetReader::formatFor($originalName);

        try {
            if ($format === null) {
                throw ValidationException::withMessages(['file' => 'Upload a CSV or Excel (.xlsx) file.']);
            }

            $absolutePath = $disk->path($path);
            $hash = hash_file('sha256', $absolutePath);

            $previous = LeadImport::query()
                ->where('lead_source_id', $source->getKey())
                ->where('file_hash', $hash)
                ->where('status', '!=', ImportStatus::Failed)
                ->first();

            if ($previous !== null) {
                throw ValidationException::withMessages(['file' => "This file was already uploaded to {$source->name} on {$previous->created_at->format('d M Y')} (import #{$previous->getKey()})."]);
            }

            try {
                $headers = $this->reader->headers($absolutePath, $format);
            } catch (Throwable $exception) {
                throw ValidationException::withMessages(['file' => 'The file could not be read: '.Str::limit($exception->getMessage(), 200)]);
            }
        } catch (ValidationException $exception) {
            $disk->delete($path);

            throw $exception;
        }

        $import = LeadImport::query()->create([
            'workspace_id' => $workspaceId,
            'lead_source_id' => $source->getKey(),
            'user_id' => $user->getKey(),
            'file_name' => Str::limit(basename($originalName), 250, ''),
            'file_path' => $path,
            'file_hash' => $hash,
            'file_size' => (int) $disk->size($path),
            'format' => $format,
            'headers' => $headers,
            'column_map' => ImportFields::guess($headers),
            'status' => ImportStatus::AwaitingMapping,
        ]);

        $this->audit->log('lead_import.uploaded', "Spreadsheet \"{$import->file_name}\" uploaded for import into {$source->name}", $import, ['import_id' => $import->getKey()], $user);

        return $import;
    }

    /**
     * Confirm the column mapping and queue the import.
     *
     * @param  array<string, ?string>  $columnMap  field => header
     *
     * @throws ValidationException
     */
    public function start(LeadImport $import, array $columnMap, bool $consentDeclared, ?string $consentWording, User $user): void
    {
        if ($import->status !== ImportStatus::AwaitingMapping) {
            throw ValidationException::withMessages(['column_map' => 'This import has already been started.']);
        }

        $map = array_filter(
            array_intersect_key($columnMap, ImportFields::Fields),
            fn (?string $header): bool => $header !== null && $header !== '',
        );

        $unknown = array_diff($map, $import->headers);

        if ($unknown !== []) {
            throw ValidationException::withMessages(['column_map' => 'These columns are not in the file: '.implode(', ', $unknown).'.']);
        }

        if (count($map) !== count(array_unique($map))) {
            throw ValidationException::withMessages(['column_map' => 'Map each column to one field only.']);
        }

        if (! isset($map['mobile']) && ! isset($map['email'])) {
            throw ValidationException::withMessages(['column_map' => 'Choose the column that holds the mobile number or the email.']);
        }

        if (! isset($map['name']) && ! isset($map['first_name'])) {
            throw ValidationException::withMessages(['column_map' => 'Choose the column that holds the customer name (or first name).']);
        }

        if ($consentDeclared && Str::length(trim((string) $consentWording)) < 10) {
            throw ValidationException::withMessages(['consent_wording' => 'Enter the consent wording these people agreed to.']);
        }

        $import->forceFill([
            'column_map' => $map,
            'consent_declared' => $consentDeclared,
            'consent_wording' => $consentDeclared || isset($map['consent']) ? (blank($consentWording) ? null : trim((string) $consentWording)) : null,
            'status' => ImportStatus::Queued,
        ])->save();

        $this->audit->log('lead_import.started', "Import of \"{$import->file_name}\" started", $import, ['fields' => array_keys($map), 'consent_declared' => $consentDeclared], $user);

        ProcessLeadImport::dispatch($import->getKey());
    }

    /**
     * Process every row not processed yet. Runs inside the import's
     * organization (the job switches into it).
     */
    public function process(LeadImport $import): void
    {
        if ($import->status->isFinished() || $import->status === ImportStatus::AwaitingMapping) {
            return;
        }

        $import->loadMissing('source');
        $path = $this->absolutePath($import);

        if ($path === null) {
            $this->fail($import, 'The uploaded file is no longer available. Upload it again.');

            return;
        }

        $import->forceFill(['status' => ImportStatus::Processing, 'started_at' => $import->started_at ?? now()])->save();

        try {
            $total = iterator_count($this->reader->rows($path, $import->format, $import->headers));
            $limit = (int) config('fynnhub.imports.max_rows');

            if ($total > $limit) {
                $this->fail($import, "The file has {$total} rows; at most {$limit} can be imported at once. Split it into smaller files.");

                return;
            }

            $import->forceFill(['total_rows' => $total])->save();

            $done = array_flip($import->rows()->pluck('row_number')->all());

            foreach ($this->reader->rows($path, $import->format, $import->headers) as $number => $row) {
                if (! isset($done[$number])) {
                    $this->processRow($import, $number, $row);
                }
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->fail($import, 'The file could not be read: '.Str::limit($exception->getMessage(), 300));

            return;
        }

        $this->complete($import);
    }

    /**
     * Mark an import that cannot continue; rows already imported stay.
     */
    public function fail(LeadImport $import, string $error): void
    {
        $import->forceFill([
            'status' => ImportStatus::Failed,
            'error' => Str::limit($error, 990),
            'completed_at' => now(),
            ...$this->counts($import),
        ])->save();

        $this->deleteFile($import);
        $this->audit->log('lead_import.failed', "Import of \"{$import->file_name}\" failed", $import, ['error' => $import->error]);
    }

    /**
     * The import's failed rows as uploaded, with the reasons, for correcting
     * and re-uploading.
     *
     * @return array{headers: list<string>, rows: iterable<list<string>>}
     */
    public function failedRows(LeadImport $import): array
    {
        $rows = $import->rows()
            ->where('status', ImportRowStatus::Failed)
            ->orderBy('row_number')
            ->lazy(500)
            ->map(fn (LeadImportRow $row): array => [
                (string) $row->row_number,
                ...array_map(fn (string $header): string => (string) (($row->values ?? [])[$header] ?? ''), $import->headers),
                implode(' ', (array) $row->errors),
            ]);

        return ['headers' => ['Row', ...$import->headers, 'Problem'], 'rows' => $rows];
    }

    /**
     * @param  array<string, string>  $row  header => value
     */
    private function processRow(LeadImport $import, int $number, array $row): void
    {
        $values = [];

        foreach ((array) $import->column_map as $field => $header) {
            $values[$field] = (string) ($row[$header] ?? '');
        }

        try {
            $result = $this->intake->ingest($this->adapter->toIncomingLead($values, $import, $number));

            $status = match (true) {
                $result->alreadyReceived => ImportRowStatus::AlreadyImported,
                $result->created => ImportRowStatus::Created,
                default => ImportRowStatus::Repeat,
            };

            $this->record($import, $number, $status, $result->lead->getKey());
        } catch (ValidationException $exception) {
            $this->record($import, $number, ImportRowStatus::Failed, errors: collect($exception->errors())->flatten()->values()->all(), values: $row);
        } catch (Throwable $exception) {
            report($exception);
            $this->record($import, $number, ImportRowStatus::Failed, errors: ['This row could not be imported because of an unexpected error. Try it again later.'], values: $row);
        }
    }

    /**
     * @param  list<string>  $errors
     * @param  array<string, string>|null  $values
     */
    private function record(LeadImport $import, int $number, ImportRowStatus $status, ?int $leadId = null, array $errors = [], ?array $values = null): void
    {
        LeadImportRow::query()->create([
            'lead_import_id' => $import->getKey(),
            'row_number' => $number,
            'status' => $status,
            'lead_id' => $leadId,
            'errors' => $errors === [] ? null : $errors,
            'values' => $values,
        ]);
    }

    private function complete(LeadImport $import): void
    {
        $import->forceFill(['status' => ImportStatus::Completed, 'completed_at' => now(), ...$this->counts($import)])->save();

        $this->deleteFile($import);
        $this->audit->log(
            'lead_import.completed',
            "Import of \"{$import->file_name}\" completed: {$import->created_rows} new, {$import->repeat_rows} added to existing leads, {$import->failed_rows} failed",
            $import,
            $this->counts($import),
        );
    }

    /**
     * @return array{created_rows: int, repeat_rows: int, already_imported_rows: int, failed_rows: int}
     */
    private function counts(LeadImport $import): array
    {
        $counts = $import->rows()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'created_rows' => (int) ($counts[ImportRowStatus::Created->value] ?? 0),
            'repeat_rows' => (int) ($counts[ImportRowStatus::Repeat->value] ?? 0),
            'already_imported_rows' => (int) ($counts[ImportRowStatus::AlreadyImported->value] ?? 0),
            'failed_rows' => (int) ($counts[ImportRowStatus::Failed->value] ?? 0),
        ];
    }

    private function absolutePath(LeadImport $import): ?string
    {
        $disk = Storage::disk((string) config('fynnhub.imports.disk'));

        return $import->file_path !== null && $disk->exists($import->file_path) ? $disk->path($import->file_path) : null;
    }

    /**
     * The upload holds customer data in plain text: it is deleted as soon
     * as it is no longer needed.
     */
    private function deleteFile(LeadImport $import): void
    {
        if ($import->file_path === null) {
            return;
        }

        Storage::disk((string) config('fynnhub.imports.disk'))->delete($import->file_path);
        $import->forceFill(['file_path' => null])->save();
    }

    /**
     * Delete an import that is not running, with its file and row results.
     * Leads it created are kept.
     *
     * @throws ValidationException
     */
    public function discard(LeadImport $import): void
    {
        if (in_array($import->status, [ImportStatus::Queued, ImportStatus::Processing], true)) {
            throw ValidationException::withMessages(['import' => 'An import cannot be deleted while it is running.']);
        }

        $this->deleteFile($import);
        $import->delete();

        $this->audit->log('lead_import.deleted', "Import of \"{$import->file_name}\" deleted (its leads are kept)", properties: ['import_id' => $import->getKey(), 'organization_id' => TenantContext::id()]);
    }
}
