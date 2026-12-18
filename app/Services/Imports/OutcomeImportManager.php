<?php

namespace App\Services\Imports;

use App\Enums\ImportStatus;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\Permission;
use App\Jobs\ProcessOutcomeImport;
use App\Models\Lead;
use App\Models\OutcomeImport;
use App\Models\User;
use App\Services\Ads\AdSpendImportManager;
use App\Services\Audit\AuditLogger;
use App\Services\Leads\SalesOutcomeRecorder;
use App\Support\BlindIndex;
use App\Support\PhoneNumber;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Sales progress for many leads at once, from a spreadsheet: upload (the
 * file is checked and its headers read), mapping (columns to fields) and
 * processing in the queue. Each row finds one lead (by its reference, or
 * the customer's mobile number or email) among the leads the uploader can
 * see, and records its step reached and outcome exactly as Record progress
 * on the lead does (SalesOutcomeRecorder), as the uploader. A step the
 * lead has already reached or passed, or the outcome it already has,
 * changes nothing, so importing the same progress again never doubles it.
 * Leads an LMS holds take their progress from the LMS and are refused.
 */
class OutcomeImportManager
{
    /**
     * Failed rows kept with their reason.
     */
    public const int MaxErrors = 100;

    public function __construct(
        private SpreadsheetReader $reader,
        private SalesOutcomeRecorder $recorder,
        private BlindIndex $index,
        private AuditLogger $audit,
    ) {}

    /**
     * Register a stored upload: readable, not imported before, headers read
     * and mapped where recognised.
     *
     * @param  string  $path  path on the imports disk
     *
     * @throws ValidationException
     */
    public function prepare(string $path, string $originalName, User $user): OutcomeImport
    {
        $disk = Storage::disk((string) config('fynnhub.imports.disk'));
        $format = SpreadsheetReader::formatFor($originalName);

        try {
            if ($format === null) {
                throw ValidationException::withMessages(['file' => 'Upload a CSV or Excel (.xlsx) file.']);
            }

            $hash = (string) hash_file('sha256', $disk->path($path));
            $previous = OutcomeImport::query()->where('file_hash', $hash)->where('status', '!=', ImportStatus::Failed)->first();

            if ($previous !== null) {
                throw ValidationException::withMessages(['file' => "This file was already uploaded on {$previous->created_at->format('d M Y')} (outcome import #{$previous->getKey()})."]);
            }

            try {
                $headers = $this->reader->headers($disk->path($path), $format);
            } catch (Throwable $exception) {
                throw ValidationException::withMessages(['file' => 'The file could not be read: '.Str::limit($exception->getMessage(), 200)]);
            }
        } catch (ValidationException $exception) {
            $disk->delete($path);

            throw $exception;
        }

        $import = OutcomeImport::query()->create([
            'user_id' => $user->getKey(),
            'file_name' => Str::limit(basename($originalName), 250, ''),
            'file_path' => $path,
            'file_hash' => $hash,
            'file_size' => (int) $disk->size($path),
            'format' => $format,
            'headers' => $headers,
            'column_map' => [...OutcomeFields::guess($headers), 'date_order' => 'dmy'],
            'status' => ImportStatus::AwaitingMapping,
        ]);

        $this->audit->log('outcome_import.uploaded', "Sales outcome file \"{$import->file_name}\" uploaded", $import, user: $user);

        return $import;
    }

    /**
     * Confirm the mapping and queue the import.
     *
     * @param  array<string, ?string>  $columnMap  field => header, plus date_order (dmy or mdy)
     *
     * @throws ValidationException
     */
    public function start(OutcomeImport $import, array $columnMap, User $user): void
    {
        if ($import->status !== ImportStatus::AwaitingMapping) {
            throw ValidationException::withMessages(['column_map' => 'This import has already been started.']);
        }

        $dateOrder = ($columnMap['date_order'] ?? 'dmy') === 'mdy' ? 'mdy' : 'dmy';
        $map = array_filter(array_intersect_key($columnMap, OutcomeFields::Fields), fn (?string $header): bool => filled($header));
        $unknown = array_diff($map, (array) $import->headers);

        if ($unknown !== []) {
            throw ValidationException::withMessages(['column_map' => 'These columns are not in the file: '.implode(', ', $unknown).'.']);
        }

        if (count($map) !== count(array_unique($map))) {
            throw ValidationException::withMessages(['column_map' => 'Map each column to one field only.']);
        }

        if (! isset($map['reference']) && ! isset($map['mobile']) && ! isset($map['email'])) {
            throw ValidationException::withMessages(['column_map' => 'Choose the column that holds the lead reference, the mobile number or the email.']);
        }

        if (! isset($map['milestone']) && ! isset($map['outcome'])) {
            throw ValidationException::withMessages(['column_map' => 'Choose the column that holds the step reached or the outcome.']);
        }

        $import->forceFill(['column_map' => [...$map, 'date_order' => $dateOrder], 'status' => ImportStatus::Queued])->save();
        $this->audit->log('outcome_import.started', "Import of \"{$import->file_name}\" started", $import, ['fields' => array_keys($map)], $user);

        ProcessOutcomeImport::dispatch($import->getKey());
    }

    /**
     * Record every row, as the member who uploaded the file and within the
     * workspaces they see. Runs inside the import's organization.
     */
    public function process(OutcomeImport $import): void
    {
        if (! in_array($import->status, [ImportStatus::Queued, ImportStatus::Processing], true)) {
            return;
        }

        $user = $import->user;
        $membership = $user?->currentMembership();

        if ($user === null || $membership === null || ! $user->hasPermission(Permission::ManageLeads)) {
            $this->fail($import, 'The member who uploaded the file may no longer record sales progress.');

            return;
        }

        $disk = Storage::disk((string) config('fynnhub.imports.disk'));

        if ($import->file_path === null || ! $disk->exists($import->file_path)) {
            $this->fail($import, 'The uploaded file is no longer available. Upload it again.');

            return;
        }

        $import->forceFill(['status' => ImportStatus::Processing, 'started_at' => $import->started_at ?? now()])->save();
        $counts = ['total_rows' => 0, 'recorded_rows' => 0, 'unchanged_rows' => 0, 'failed_rows' => 0];
        $errors = [];
        $restriction = TenantContext::workspaceIds();

        try {
            TenantContext::restrictToWorkspaces($membership->visibleWorkspaceIds());

            foreach ($this->reader->rows($disk->path($import->file_path), $import->format, (array) $import->headers) as $number => $row) {
                if (++$counts['total_rows'] > (int) config('fynnhub.imports.max_rows')) {
                    $this->fail($import, 'The file has more than '.config('fynnhub.imports.max_rows').' rows. Split it into smaller files.');

                    return;
                }

                try {
                    $counts[$this->record($import, $number, $row, $user) ? 'recorded_rows' : 'unchanged_rows']++;
                } catch (ValidationException $exception) {
                    $counts['failed_rows']++;
                    $this->keepError($errors, $number, (string) collect($exception->errors())->flatten()->first());
                } catch (Throwable $exception) {
                    report($exception);
                    $counts['failed_rows']++;
                    $this->keepError($errors, $number, 'This row could not be recorded because of an unexpected error. Try it again later.');
                }
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->fail($import, 'The file could not be read: '.Str::limit($exception->getMessage(), 300));

            return;
        } finally {
            TenantContext::restrictToWorkspaces($restriction);
        }

        $import->forceFill([...$counts, 'status' => ImportStatus::Completed, 'errors' => $errors === [] ? null : $errors, 'completed_at' => now()])->save();
        $this->deleteFile($import);
        $this->audit->log(
            'outcome_import.completed',
            "Sales outcome file \"{$import->file_name}\" imported: {$counts['recorded_rows']} recorded, {$counts['unchanged_rows']} unchanged, {$counts['failed_rows']} not recorded",
            $import,
            $counts,
        );
    }

    /**
     * Mark an import that cannot continue; progress already recorded stays.
     */
    public function fail(OutcomeImport $import, string $error): void
    {
        $import->forceFill(['status' => ImportStatus::Failed, 'error' => Str::limit($error, 990), 'completed_at' => now()])->save();
        $this->deleteFile($import);
        $this->audit->log('outcome_import.failed', "Import of \"{$import->file_name}\" failed", $import, ['error' => $import->error]);
    }

    /**
     * Delete an import that is not running, with its file. Progress it
     * recorded stays on the leads.
     *
     * @throws ValidationException
     */
    public function discard(OutcomeImport $import, ?User $user = null): void
    {
        if (in_array($import->status, [ImportStatus::Queued, ImportStatus::Processing], true)) {
            throw ValidationException::withMessages(['import' => 'An import cannot be deleted while it is running.']);
        }

        $this->deleteFile($import);
        $import->delete();
        $this->audit->log('outcome_import.deleted', "Sales outcome import \"{$import->file_name}\" deleted (progress it recorded stays)", properties: ['import_id' => $import->getKey()], user: $user);
    }

    /**
     * Records one row; false when the lead already has its step and outcome.
     *
     * @param  array<string, string>  $row  header => value
     *
     * @throws ValidationException
     */
    private function record(OutcomeImport $import, int $number, array $row, User $user): bool
    {
        $map = (array) $import->column_map;
        $value = fn (string $field): string => isset($map[$field]) ? trim((string) ($row[$map[$field]] ?? '')) : '';
        $milestone = $this->milestone($value('milestone'));
        $outcome = $this->outcome($value('outcome'));

        if ($milestone === null && $outcome === null) {
            throw self::problem('No step reached or outcome.');
        }

        $lead = $this->lead($value('reference'), $value('mobile'), $value('email'));

        if ($lead->isErased()) {
            throw self::problem("The customer's data on lead {$lead->reference} was erased, so it cannot change.");
        }

        if (! $this->recorder->canRecord($lead)) {
            throw self::problem("Lead {$lead->reference} is with the LMS, so its progress comes from there.");
        }

        $newMilestone = $milestone !== null && $milestone->isAfter($lead->lms_milestone) ? $milestone : null;
        $newOutcome = $outcome !== null && $outcome !== $lead->lms_outcome ? $outcome : null;

        if ($newMilestone === null && $newOutcome === null) {
            return false;
        }

        $prefix = 'Imported from "'.$import->file_name.'", row '.$number;
        $note = $value('note');

        $this->recorder->record($lead, [
            'milestone' => $newMilestone?->value,
            'outcome' => $newOutcome?->value,
            'amount' => in_array($newMilestone, [LmsMilestone::Approved, LmsMilestone::Disbursed], true) ? $this->amount($value('amount')) : null,
            'occurred_at' => $this->occurredAt($value('date'), (string) ($map['date_order'] ?? 'dmy'), $lead),
            'note' => $prefix.($note === '' ? '' : ': '.Str::limit($note, 990 - mb_strlen($prefix), '')),
        ], $user);

        return true;
    }

    /**
     * The one lead the row names, among the leads the uploader can see.
     *
     * @throws ValidationException
     */
    private function lead(string $reference, string $mobile, string $email): Lead
    {
        if ($reference !== '') {
            return Lead::query()->with('contact')->where('reference', Str::upper($reference))->first()
                ?? throw self::problem('No lead has the reference '.Str::limit($reference, 30).'.');
        }

        if ($mobile !== '') {
            $normalised = PhoneNumber::normalise($mobile) ?? throw self::problem('The mobile number is not a valid Indian mobile number.');
            [$column, $hash, $what] = ['mobile_hash', $this->index->mobile($normalised), 'this mobile number'];
        } elseif ($email !== '') {
            [$column, $hash, $what] = ['email_hash', $this->index->email($email), 'this email'];
        } else {
            throw self::problem('No lead reference, mobile number or email.');
        }

        $leads = Lead::query()
            ->with('contact')
            ->whereHas('contact', fn (Builder $query) => $query->where($column, $hash))
            ->orderByDesc('received_at')
            ->limit(4)
            ->get();

        return match ($leads->count()) {
            0 => throw self::problem("No lead has {$what}."),
            1 => $leads->sole(),
            default => throw self::problem("Several leads have {$what} (".$leads->take(3)->pluck('reference')->implode(', ').($leads->count() > 3 ? ', …' : '').'): give the lead reference.'),
        };
    }

    /**
     * A step a team member can record, written as its name in any case and
     * with any punctuation ("In process", "in_process", "IN-PROCESS").
     *
     * @throws ValidationException
     */
    private function milestone(string $value): ?LmsMilestone
    {
        if ($value === '') {
            return null;
        }

        foreach (SalesOutcomeRecorder::Milestones as $milestone) {
            if (self::key($value) === self::key($milestone->getLabel())) {
                return $milestone;
            }
        }

        throw self::problem('"'.Str::limit($value, 40).'" is not a step: use '.implode(', ', array_map(fn (LmsMilestone $milestone): string => $milestone->getLabel(), SalesOutcomeRecorder::Milestones)).'.');
    }

    /**
     * An outcome a team member can record, written as its name in any case
     * and with any punctuation.
     *
     * @throws ValidationException
     */
    private function outcome(string $value): ?LmsOutcome
    {
        if ($value === '') {
            return null;
        }

        foreach (SalesOutcomeRecorder::Outcomes as $outcome) {
            if (self::key($value) === self::key($outcome->getLabel())) {
                return $outcome;
            }
        }

        throw self::problem('"'.Str::limit($value, 40).'" is not an outcome: use '.implode(', ', array_map(fn (LmsOutcome $outcome): string => $outcome->getLabel(), SalesOutcomeRecorder::Outcomes)).'.');
    }

    /**
     * @throws ValidationException
     */
    private function amount(string $value): ?float
    {
        if ($value === '') {
            return null;
        }

        $amount = AdSpendImportManager::parseNumber($value);

        return $amount !== null && $amount >= 0 ? $amount : throw self::problem('"'.Str::limit($value, 30).'" is not an amount.');
    }

    /**
     * The day in the organization's time zone, no earlier than the moment
     * the lead arrived; null (now) without a date.
     *
     * @throws ValidationException
     */
    private function occurredAt(string $value, string $order, Lead $lead): ?string
    {
        if ($value === '') {
            return null;
        }

        $day = AdSpendImportManager::parseDate($value, $order) ?? throw self::problem('"'.Str::limit($value, 30).'" is not a date.');
        $timezone = TenantContext::timezone();
        $received = CarbonImmutable::instance($lead->received_at)->setTimezone($timezone);

        if ($day->toDateString() < $received->toDateString()) {
            throw self::problem("{$day->format('d M Y')} is before lead {$lead->reference} arrived ({$received->format('d M Y')}).");
        }

        return CarbonImmutable::parse($day->toDateString(), $timezone)->max($received)->toIso8601String();
    }

    /**
     * @param  list<array{row: int, message: string}>  $errors
     */
    private function keepError(array &$errors, int $number, string $message): void
    {
        if (count($errors) < self::MaxErrors) {
            $errors[] = ['row' => $number, 'message' => $message];
        }
    }

    /**
     * The upload holds customer data: it is deleted once it is no longer
     * needed.
     */
    private function deleteFile(OutcomeImport $import): void
    {
        if ($import->file_path === null) {
            return;
        }

        Storage::disk((string) config('fynnhub.imports.disk'))->delete($import->file_path);
        $import->forceFill(['file_path' => null])->save();
    }

    private static function key(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower($value)));
    }

    private static function problem(string $message): ValidationException
    {
        return ValidationException::withMessages(['row' => $message]);
    }
}
