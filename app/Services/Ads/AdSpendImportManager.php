<?php

namespace App\Services\Ads;

use App\Enums\AdDataSource;
use App\Enums\ImportStatus;
use App\Jobs\ProcessAdSpendImport;
use App\Models\AdAccount;
use App\Models\AdSpendImport;
use App\Models\AdSpendSnapshot;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Imports\SpreadsheetReader;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Imports daily campaign spend exported from an ad platform. Rows of the
 * same day and campaign are added up (exports by ad set or ad), then each
 * day and campaign replaces what was stored for it, so importing an
 * overlapping or corrected export never counts spend twice.
 */
class AdSpendImportManager
{
    /**
     * Failed rows kept with their reason.
     */
    public const int MaxErrors = 100;

    public function __construct(private SpreadsheetReader $reader, private AuditLogger $audit) {}

    /**
     * Register a stored upload: readable, not imported into this account
     * before, headers read and mapped where recognised.
     *
     * @param  string  $path  path on the imports disk
     *
     * @throws ValidationException
     */
    public function prepare(string $path, string $originalName, AdAccount $account, User $user): AdSpendImport
    {
        $disk = Storage::disk((string) config('fynnhub.imports.disk'));
        $format = SpreadsheetReader::formatFor($originalName);

        try {
            if ($format === null) {
                throw ValidationException::withMessages(['file' => 'Upload a CSV or Excel (.xlsx) file.']);
            }

            $hash = (string) hash_file('sha256', $disk->path($path));
            $previous = AdSpendImport::query()
                ->where('ad_account_id', $account->getKey())
                ->where('file_hash', $hash)
                ->where('status', '!=', ImportStatus::Failed)
                ->first();

            if ($previous !== null) {
                throw ValidationException::withMessages(['file' => "This file was already imported into {$account->name} on {$previous->created_at->format('d M Y')}."]);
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

        $import = AdSpendImport::query()->create([
            'workspace_id' => $account->workspace_id,
            'ad_account_id' => $account->getKey(),
            'user_id' => $user->getKey(),
            'file_name' => Str::limit(basename($originalName), 250, ''),
            'file_path' => $path,
            'file_hash' => $hash,
            'file_size' => (int) $disk->size($path),
            'format' => $format,
            'headers' => $headers,
            'column_map' => [...AdSpendFields::guess($headers), 'date_order' => 'dmy'],
            'status' => ImportStatus::AwaitingMapping,
        ]);

        $this->audit->log('ad_spend_import.uploaded', "Spend file \"{$import->file_name}\" uploaded for {$account->name}", $import, user: $user);

        return $import;
    }

    /**
     * Confirm the mapping and queue the import.
     *
     * @param  array<string, ?string>  $columnMap  field => header, plus date_order (dmy or mdy)
     *
     * @throws ValidationException
     */
    public function start(AdSpendImport $import, array $columnMap, User $user): void
    {
        if ($import->status !== ImportStatus::AwaitingMapping) {
            throw ValidationException::withMessages(['column_map' => 'This import has already been started.']);
        }

        $dateOrder = ($columnMap['date_order'] ?? 'dmy') === 'mdy' ? 'mdy' : 'dmy';
        $map = array_filter(array_intersect_key($columnMap, AdSpendFields::Fields), fn (?string $header): bool => filled($header));
        $unknown = array_diff($map, $import->headers);

        if ($unknown !== []) {
            throw ValidationException::withMessages(['column_map' => 'These columns are not in the file: '.implode(', ', $unknown).'.']);
        }

        if (count($map) !== count(array_unique($map))) {
            throw ValidationException::withMessages(['column_map' => 'Map each column to one field only.']);
        }

        if (! isset($map['date'], $map['spend'])) {
            throw ValidationException::withMessages(['column_map' => 'Choose the columns that hold the day and the spend.']);
        }

        if (! isset($map['campaign_id']) && ! isset($map['campaign_name'])) {
            throw ValidationException::withMessages(['column_map' => 'Choose the column that holds the campaign ID or name.']);
        }

        $import->forceFill(['column_map' => [...$map, 'date_order' => $dateOrder], 'status' => ImportStatus::Queued])->save();
        $this->audit->log('ad_spend_import.started', "Import of \"{$import->file_name}\" started", $import, ['fields' => array_keys($map)], $user);

        ProcessAdSpendImport::dispatch($import->getKey());
    }

    public function process(AdSpendImport $import): void
    {
        if (! in_array($import->status, [ImportStatus::Queued, ImportStatus::Processing], true)) {
            return;
        }

        $disk = Storage::disk((string) config('fynnhub.imports.disk'));

        if (! $disk->exists($import->file_path)) {
            $this->fail($import, 'The uploaded file is no longer available. Upload it again.');

            return;
        }

        $import->forceFill(['status' => ImportStatus::Processing])->save();
        $account = $import->adAccount;
        $map = (array) $import->column_map;
        $totals = [];
        $errors = [];
        $failed = 0;
        $rowCount = 0;

        try {
            foreach ($this->reader->rows($disk->path($import->file_path), $import->format, $import->headers) as $number => $row) {
                $rowCount++;

                if ($rowCount > (int) config('fynnhub.imports.max_rows')) {
                    $this->fail($import, 'The file has more than '.config('fynnhub.imports.max_rows').' rows. Split it into smaller files.');

                    return;
                }

                try {
                    $figures = $this->figures($row, $map, $account);
                } catch (ValidationException $exception) {
                    $failed++;

                    if (count($errors) < self::MaxErrors) {
                        $errors[] = ['row' => $number, 'message' => collect($exception->errors())->flatten()->first()];
                    }

                    continue;
                }

                $key = $figures['date'].'|'.$figures['campaign_key'];
                $totals[$key] = isset($totals[$key]) ? $this->add($totals[$key], $figures) : $figures;
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->fail($import, 'The file could not be read: '.Str::limit($exception->getMessage(), 300));

            return;
        }

        DB::transaction(function () use ($import, $account, $totals): void {
            foreach ($totals as $figures) {
                AdSpendSnapshot::query()->updateOrCreate(
                    ['ad_account_id' => $account->getKey(), 'date' => CarbonImmutable::parse($figures['date']), 'campaign_key' => $figures['campaign_key']],
                    [
                        'workspace_id' => $account->workspace_id,
                        'campaign_id' => $figures['campaign_id'],
                        'campaign_name' => $figures['campaign_name'],
                        'spend' => round($figures['spend'], 2),
                        'impressions' => $figures['impressions'],
                        'clicks' => $figures['clicks'],
                        'reported_leads' => $figures['leads'],
                        'currency' => $account->currency,
                        'source' => AdDataSource::Import,
                        'ad_spend_import_id' => $import->getKey(),
                        'fetched_at' => now(),
                    ],
                );
            }
        });

        $dates = array_column($totals, 'date');
        $import->forceFill([
            'status' => ImportStatus::Completed,
            'total_rows' => $rowCount,
            'imported_rows' => $rowCount - $failed,
            'failed_rows' => $failed,
            'errors' => $errors === [] ? null : $errors,
            'date_from' => $dates === [] ? null : min($dates),
            'date_until' => $dates === [] ? null : max($dates),
            'completed_at' => now(),
        ])->save();

        $this->audit->log('ad_spend_import.completed', "Spend file \"{$import->file_name}\" imported: ".count($totals)." campaign days, {$failed} rows not imported", $import, [
            'campaign_days' => count($totals),
            'failed_rows' => $failed,
        ]);
    }

    public function fail(AdSpendImport $import, string $error): void
    {
        $import->forceFill(['status' => ImportStatus::Failed, 'error' => Str::limit($error, 990), 'completed_at' => now()])->save();
        $this->audit->log('ad_spend_import.failed', "Import of \"{$import->file_name}\" failed", $import, ['error' => $import->error]);
    }

    /**
     * Read one row.
     *
     * @param  array<string, string>  $row
     * @param  array<string, string>  $map
     * @return array{date: string, campaign_key: string, campaign_id: ?string, campaign_name: ?string, spend: float, impressions: int, clicks: int, leads: int}
     *
     * @throws ValidationException
     */
    public function figures(array $row, array $map, AdAccount $account): array
    {
        $value = fn (string $field): string => isset($map[$field]) ? trim((string) ($row[$map[$field]] ?? '')) : '';
        $campaignId = $value('campaign_id') === '' ? null : mb_substr($value('campaign_id'), 0, 100);
        $campaignName = $value('campaign_name') === '' ? null : mb_substr($value('campaign_name'), 0, 255);
        $key = AdSpendSnapshot::campaignKey($campaignId, $campaignName);

        if ($key === null) {
            throw ValidationException::withMessages(['campaign' => 'No campaign ID or name (a totals row?).']);
        }

        $date = self::parseDate($value('date'), (string) ($map['date_order'] ?? 'dmy'));
        $today = CarbonImmutable::now(TenantContext::organization()?->timezone ?? (string) config('app.timezone'))->startOfDay();

        if ($date === null) {
            throw ValidationException::withMessages(['date' => "\"{$value('date')}\" is not a date."]);
        }

        if ($date->gt($today->addDay()) || $date->lt($today->subYears(5))) {
            throw ValidationException::withMessages(['date' => "{$date->toDateString()} is not a day spend can be reported for."]);
        }

        $currency = strtoupper($value('currency'));

        if ($currency !== '' && $currency !== strtoupper($account->currency)) {
            throw ValidationException::withMessages(['currency' => "Spend is in {$currency}, but {$account->name} reports in {$account->currency}."]);
        }

        $spend = self::parseNumber($value('spend'));

        if ($spend === null || $spend < 0) {
            throw ValidationException::withMessages(['spend' => "\"{$value('spend')}\" is not an amount spent."]);
        }

        return [
            'date' => $date->toDateString(),
            'campaign_key' => $key,
            'campaign_id' => $campaignId,
            'campaign_name' => $campaignName,
            'spend' => $spend,
            'impressions' => self::count($value('impressions')),
            'clicks' => self::count($value('clicks')),
            'leads' => self::count($value('leads')),
        ];
    }

    /**
     * ISO dates, spreadsheet dates and serial numbers, day/month or
     * month/day numbers as chosen, and dates with month names.
     */
    public static function parseDate(string $value, string $order = 'dmy'): ?CarbonImmutable
    {
        $value = trim($value);

        try {
            return match (true) {
                $value === '' => null,
                preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T].*)?$/', $value, $iso) === 1 => checkdate((int) $iso[2], (int) $iso[3], (int) $iso[1]) ? CarbonImmutable::create((int) $iso[1], (int) $iso[2], (int) $iso[3]) : null,
                preg_match('/^\d{5}(\.\d+)?$/', $value) === 1 => CarbonImmutable::create(1899, 12, 30)->addDays((int) $value),
                preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2}|\d{4})$#', $value, $parts) === 1 => self::fromParts($parts, $order),
                default => self::fromWords($value),
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * "₹1,234.50", "1.234,50", "$ 99" → the number; empty is 0; null when it is not a number.
     */
    public static function parseNumber(string $value): ?float
    {
        if (trim($value) === '') {
            return 0.0;
        }

        $value = trim((string) preg_replace('/[^\d.,\-]/u', '', $value));

        if (preg_match('/\d/', $value) !== 1) {
            return null;
        }

        $comma = strrpos($value, ',');
        $dot = strrpos($value, '.');

        if ($comma !== false && ($dot === false || $comma > $dot) && preg_match('/,\d{1,2}$/', $value) === 1) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        } else {
            $value = str_replace(',', '', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private static function count(string $value): int
    {
        return max(0, (int) round(self::parseNumber($value) ?? 0));
    }

    /**
     * @param  array<int, string>  $parts
     */
    private static function fromParts(array $parts, string $order): ?CarbonImmutable
    {
        [$day, $month] = $order === 'mdy' ? [(int) $parts[2], (int) $parts[1]] : [(int) $parts[1], (int) $parts[2]];
        $year = (int) $parts[3] < 100 ? 2000 + (int) $parts[3] : (int) $parts[3];

        return checkdate($month, $day, $year) ? CarbonImmutable::create($year, $month, $day) : null;
    }

    private static function fromWords(string $value): ?CarbonImmutable
    {
        foreach (['d M Y', 'd F Y', 'M d, Y', 'F d, Y', 'd-M-Y', 'd-M-y', 'M j, Y'] as $format) {
            $date = CarbonImmutable::createFromFormat('!'.$format, $value);

            if ($date !== null && $date->format($format) === $value) {
                return $date;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $total
     * @param  array<string, mixed>  $figures
     * @return array<string, mixed>
     */
    private function add(array $total, array $figures): array
    {
        foreach (['spend', 'impressions', 'clicks', 'leads'] as $metric) {
            $total[$metric] += $figures[$metric];
        }

        $total['campaign_name'] ??= $figures['campaign_name'];

        return $total;
    }
}
