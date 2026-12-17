<?php

namespace App\Services\Seo;

use App\Enums\SeoDevice;
use App\Models\SeoCompetitor;
use App\Models\SeoCompetitorRanking;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use App\Models\User;
use App\Services\Ads\AdSpendImportManager;
use App\Services\Audit\AuditLogger;
use App\Services\Imports\SpreadsheetReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Imports keyword positions exported from a rank tracker (Semrush, Ahrefs,
 * SE Ranking…) or from Search Console's performance report, for the
 * client's site or for one of its competitors. Keywords not tracked yet are
 * added. A keyword's position for a day is replaced when imported again;
 * its ranking URL, search volume and group only when the new file has
 * those columns (a list of tags gives its first).
 */
class SeoRankingImporter
{
    /**
     * Field => recognised headers.
     *
     * @var array<string, list<string>>
     */
    public const array Columns = [
        'keyword' => ['keyword', 'keywords', 'query', 'top queries', 'search term', 'search query'],
        'position' => ['position', 'rank', 'current position', 'pos', 'average position', 'ranking', 'google position'],
        'date' => ['date', 'day', 'date checked', 'checked', 'last update', 'timestamp'],
        'url' => ['url', 'ranking url', 'landing page', 'page', 'current url', 'target url'],
        'location' => ['location', 'country', 'city', 'region', 'database'],
        'device' => ['device'],
        'volume' => ['search volume', 'volume', 'sv'],
        'group' => ['group', 'keyword group', 'tag', 'tags', 'category', 'folder'],
    ];

    public function __construct(private SpreadsheetReader $reader, private AuditLogger $audit) {}

    /**
     * @param  SeoCompetitor|null  $competitor  whose positions the file holds; the client's site when null
     * @return array{imported: int, keywords_added: int, failed: int, errors: list<array{row: int, message: string}>}
     *
     * @throws ValidationException when the file cannot be read or lacks the keyword or position
     */
    public function import(SeoProject $project, string $absolutePath, string $originalName, User $actor, ?SeoCompetitor $competitor = null): array
    {
        if ($competitor !== null && $competitor->seo_project_id !== $project->getKey()) {
            throw ValidationException::withMessages(['competitor' => 'Choose a competitor of this site.']);
        }

        $format = SpreadsheetReader::formatFor($originalName) ?? throw ValidationException::withMessages(['file' => 'Upload a CSV or Excel (.xlsx) file.']);

        try {
            $headers = $this->reader->headers($absolutePath, $format);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages(['file' => 'The file could not be read: '.Str::limit($exception->getMessage(), 200)]);
        }

        $map = $this->guess($headers);

        if (! isset($map['keyword'], $map['position'])) {
            throw ValidationException::withMessages(['file' => 'The file needs a keyword column ("Keyword" or "Query") and a position column ("Position").']);
        }

        $result = ['imported' => 0, 'keywords_added' => 0, 'failed' => 0, 'errors' => []];
        $today = CarbonImmutable::today();
        $rows = 0;

        DB::transaction(function () use ($project, $competitor, $absolutePath, $format, $headers, $map, $today, &$result, &$rows): void {
            foreach ($this->reader->rows($absolutePath, $format, $headers) as $number => $row) {
                if (++$rows > (int) config('fynnhub.seo.ranking_import_max_rows')) {
                    throw ValidationException::withMessages(['file' => 'The file has more than '.config('fynnhub.seo.ranking_import_max_rows').' rows. Split it into smaller files.']);
                }

                $value = fn (string $field): string => isset($map[$field]) ? trim((string) ($row[$map[$field]] ?? '')) : '';
                $keyword = mb_strtolower(mb_substr($value('keyword'), 0, 191));
                $date = $value('date') === '' ? $today : AdSpendImportManager::parseDate($value('date'));
                $position = $this->position($value('position'));
                $problem = match (true) {
                    $keyword === '' => 'No keyword.',
                    $date === null => "\"{$value('date')}\" is not a date.",
                    $date->isFuture() => "{$date->toDateString()} is in the future.",
                    $position === false => "\"{$value('position')}\" is not a position.",
                    default => null,
                };

                if ($problem !== null) {
                    $result['failed']++;

                    if (count($result['errors']) < 100) {
                        $result['errors'][] = ['row' => $number, 'message' => $problem];
                    }

                    continue;
                }

                $group = $this->group($value('group'));
                $trackedKeyword = SeoKeyword::query()->firstOrCreate(
                    ['seo_project_id' => $project->getKey(), 'keyword' => $keyword, 'location' => mb_substr($value('location'), 0, 100), 'device' => $this->device($value('device'))],
                    ['target_url' => $competitor === null && $value('url') !== '' ? mb_substr($value('url'), 0, 500) : null, 'group' => $group],
                );

                if ($trackedKeyword->wasRecentlyCreated) {
                    $result['keywords_added']++;
                } elseif ($group !== null && $trackedKeyword->group !== $group) {
                    $trackedKeyword->forceFill(['group' => $group])->save();
                }

                if ($competitor !== null) {
                    SeoCompetitorRanking::query()->updateOrCreate(
                        ['seo_competitor_id' => $competitor->getKey(), 'seo_keyword_id' => $trackedKeyword->getKey(), 'date' => $date->startOfDay()],
                        ['position' => $position, ...(isset($map['url']) ? ['url' => $value('url') === '' ? null : mb_substr($value('url'), 0, 500)] : [])],
                    );
                    $result['imported']++;

                    continue;
                }

                SeoRanking::query()->updateOrCreate(
                    ['seo_keyword_id' => $trackedKeyword->getKey(), 'date' => $date->startOfDay(), 'source' => SeoRanking::SourceImport],
                    [
                        'position' => $position,
                        ...(isset($map['url']) ? ['url' => $value('url') === '' ? null : mb_substr($value('url'), 0, 500)] : []),
                        ...(isset($map['volume']) ? ['search_volume' => $value('volume') === '' ? null : (int) (AdSpendImportManager::parseNumber($value('volume')) ?? 0)] : []),
                    ],
                );
                $result['imported']++;
            }
        });

        $this->audit->log('seo_rankings.imported', 'Rankings imported for '.($competitor === null ? $project->domain : "{$competitor->domain}, a competitor of {$project->domain}").": {$result['imported']} positions, {$result['keywords_added']} new keywords", $project, [
            'imported' => $result['imported'],
            'failed' => $result['failed'],
            'competitor_id' => $competitor?->getKey(),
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
     * A position (1–1000, decimals allowed for Search Console averages),
     * null when not ranking, false when it is not a position.
     */
    private function position(string $value): float|false|null
    {
        $value = mb_strtolower(trim($value));

        if ($value === '' || $value === '-' || str_starts_with($value, '>') || in_array($value, ['not ranking', 'not in top 100', 'n/a', 'none'], true)) {
            return null;
        }

        $number = AdSpendImportManager::parseNumber($value);

        return $number !== null && $number >= 1 && $number <= 1000 ? round($number, 1) : false;
    }

    /**
     * The group named in the file: the first of a list of tags.
     */
    private function group(string $value): ?string
    {
        $first = trim((string) preg_split('/[,;|]/', $value)[0]);

        return $first === '' ? null : mb_substr($first, 0, 100);
    }

    private function device(string $value): SeoDevice
    {
        return str_contains(mb_strtolower($value), 'mobile') || str_contains(mb_strtolower($value), 'phone') ? SeoDevice::Mobile : SeoDevice::Desktop;
    }
}
