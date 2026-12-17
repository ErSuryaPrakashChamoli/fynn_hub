<?php

namespace App\Services\Reputation;

use App\Models\ReputationSource;
use App\Models\User;
use App\Services\Ads\AdSpendImportManager;
use App\Services\Audit\AuditLogger;
use App\Services\Imports\SpreadsheetReader;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Imports reviews or mentions into a source from a CSV or Excel export
 * (Google Business Profile, app store consoles, review and listening
 * tools). Rows already recorded (same ID, or the same author, day and
 * text) are skipped, so an export can be imported again as it grows. A
 * listening tool's column saying where a mention was posted is kept as its
 * channel.
 */
class ReputationImporter
{
    /**
     * Field => recognised headers.
     *
     * @var array<string, list<string>>
     */
    public const array Columns = [
        'body' => ['review', 'review text', 'text', 'comment', 'comments', 'content', 'body', 'message', 'mention', 'post', 'feedback', 'snippet'],
        'rating' => ['rating', 'stars', 'star rating', 'score', 'star'],
        'author_name' => ['author', 'reviewer', 'reviewer name', 'name', 'user', 'user name', 'username', 'customer'],
        'published_at' => ['date', 'review date', 'published', 'published at', 'created', 'created at', 'create time', 'time', 'timestamp', 'posted', 'posted at', 'review submit date and time'],
        'url' => ['url', 'link', 'review link', 'permalink', 'review url'],
        'external_id' => ['id', 'review id', 'external id', 'mention id', 'post id'],
        'title' => ['title', 'headline', 'subject', 'review title'],
        'channel' => ['channel', 'source', 'source type', 'platform', 'network', 'social network', 'site', 'domain'],
    ];

    /**
     * Star ratings written as words, as Google exports them.
     */
    private const array RatingWords = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5];

    public function __construct(private SpreadsheetReader $reader, private Reputation $reputation, private AuditLogger $audit) {}

    /**
     * @return array{imported: int, duplicates: int, failed: int, errors: list<array{row: int, message: string}>}
     *
     * @throws ValidationException when the file cannot be read or has no text or rating column
     */
    public function import(ReputationSource $source, string $absolutePath, string $originalName, User $actor): array
    {
        $format = SpreadsheetReader::formatFor($originalName) ?? throw ValidationException::withMessages(['file' => 'Upload a CSV or Excel (.xlsx) file.']);

        try {
            $headers = $this->reader->headers($absolutePath, $format);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages(['file' => 'The file could not be read: '.Str::limit($exception->getMessage(), 200)]);
        }

        $map = $this->guess($headers);

        if (! isset($map['body']) && ! isset($map['rating'])) {
            throw ValidationException::withMessages(['file' => 'The file needs a column with the text ("Review", "Comment" or "Text") or the rating ("Rating" or "Stars").']);
        }

        $result = ['imported' => 0, 'duplicates' => 0, 'failed' => 0, 'errors' => []];
        $rows = 0;

        DB::transaction(function () use ($source, $absolutePath, $format, $headers, $map, $actor, &$result, &$rows): void {
            foreach ($this->reader->rows($absolutePath, $format, $headers) as $number => $row) {
                if (++$rows > (int) config('fynnhub.reputation.import_max_rows')) {
                    throw ValidationException::withMessages(['file' => 'The file has more than '.config('fynnhub.reputation.import_max_rows').' rows. Split it into smaller files.']);
                }

                $value = fn (string $field): string => isset($map[$field]) ? trim((string) ($row[$map[$field]] ?? '')) : '';
                $rating = $this->rating($value('rating'));
                $publishedAt = $this->date($value('published_at'));
                $problem = match (true) {
                    $value('body') === '' && $value('rating') === '' => 'No text or rating.',
                    $rating === false => "\"{$value('rating')}\" is not a rating from 1 to 5.",
                    $publishedAt === false => "\"{$value('published_at')}\" is not a date.",
                    default => null,
                };

                if ($problem === null) {
                    try {
                        $item = $this->reputation->record($source, [
                            'body' => $value('body'),
                            'rating' => $rating,
                            'author_name' => $value('author_name'),
                            'published_at' => $publishedAt?->toIso8601String(),
                            'url' => $value('url'),
                            'external_id' => $value('external_id'),
                            'title' => $value('title'),
                            'channel' => $value('channel'),
                        ], $actor);
                    } catch (ValidationException $exception) {
                        $problem = (string) (collect($exception->errors())->flatten()->first() ?? $exception->getMessage());
                    }
                }

                if ($problem !== null) {
                    $result['failed']++;

                    if (count($result['errors']) < 100) {
                        $result['errors'][] = ['row' => $number, 'message' => $problem];
                    }

                    continue;
                }

                $item === null ? $result['duplicates']++ : $result['imported']++;
            }
        });

        $this->audit->log('reputation.imported', "Imported {$result['imported']} items into {$source->name}", $source, [
            'imported' => $result['imported'],
            'duplicates' => $result['duplicates'],
            'failed' => $result['failed'],
        ], $actor);

        return $result;
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    private function guess(array $headers): array
    {
        $map = [];

        foreach (self::Columns as $field => $names) {
            foreach ($headers as $header) {
                if (in_array(trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($header))), $names, true) && ! in_array($header, $map, true)) {
                    $map[$field] = $header;

                    break;
                }
            }
        }

        return $map;
    }

    /**
     * "5", "4 stars", "4/5", "4.0" or "FOUR"; null when blank, false when
     * it is not a rating from 1 to 5.
     */
    private function rating(string $value): int|false|null
    {
        $value = mb_strtolower(trim($value));

        if ($value === '') {
            return null;
        }

        if (isset(self::RatingWords[$value])) {
            return self::RatingWords[$value];
        }

        if (preg_match('/^(\d+(?:\.0+)?)(?:\s*(?:\/\s*5|stars?|out of 5))?$/', $value, $match) !== 1) {
            return false;
        }

        $rating = (int) $match[1];

        return $rating >= 1 && $rating <= 5 ? $rating : false;
    }

    /**
     * A date and time from the export, in the organisation's timezone when
     * it has none; dates are read day first. Null when blank, false when it
     * is not a date.
     */
    private function date(string $value): CarbonImmutable|false|null
    {
        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $value) === 1) {
            try {
                return CarbonImmutable::parse($value, TenantContext::timezone());
            } catch (Throwable) {
                return false;
            }
        }

        $date = AdSpendImportManager::parseDate($value);

        return $date === null ? false : CarbonImmutable::parse($date->toDateString(), TenantContext::timezone());
    }
}
