<?php

namespace Database\Seeders\Demo;

use App\Enums\PageSpeedStrategy;
use App\Enums\SeoAuditFrequency;
use App\Enums\SeoAuditStatus;
use App\Enums\SeoDevice;
use App\Enums\SeoSpeedCheckStatus;
use App\Models\SeoAudit;
use App\Models\SeoCompetitorRanking;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use App\Models\SeoSpeedCheck;
use App\Services\Seo\SeoProjects;
use App\Services\Seo\SiteAuditor;
use App\Support\Tenancy\TenantContext;

/**
 * Marketing → SEO: a project with keywords, rankings over eight weeks, a
 * competitor, a site audit and speed checks.
 */
class SeoSeeder extends DemoModuleSeeder
{
    /**
     * Keyword => [group, position eight weeks ago, position now, searches a month].
     *
     * @var array<string, array{string, int, int, int}>
     */
    private const array Keywords = [
        'home loan mumbai' => ['Home loans', 18, 8, 5400],
        'home loan interest rate' => ['Home loans', 34, 21, 33100],
        'home loan eligibility calculator' => ['Home loans', 12, 4, 14800],
        'balance transfer home loan' => ['Home loans', 22, 13, 6600],
        'loan against property pune' => ['Property loans', 9, 6, 880],
        'loan against property documents' => ['Property loans', 15, 17, 1300],
        'first home buyer checklist' => ['Guides', 28, 3, 720],
        'stamp duty maharashtra' => ['Guides', 41, 26, 18100],
    ];

    public function guide(): array
    {
        return [
            'Marketing → SEO' => 'Keywords with eight weeks of positions, a competitor, a site audit with issues, speed checks',
        ];
    }

    public function run(): void
    {
        mt_srand(77);

        $by = $this->member('marketing');
        $project = SeoProject::query()->create([
            'workspace_id' => $this->client(self::LendingClient)->getKey(),
            'name' => 'Sunrise: organic search',
            'domain' => 'sunrise.example',
            'start_url' => 'https://www.sunrise.example/',
            'audit_frequency' => SeoAuditFrequency::Manual,
            'is_active' => true,
            'created_by_user_id' => $by->getKey(),
        ]);

        $this->rankings($project);
        $this->audit($project);
        $this->speed($project);
    }

    private function rankings(SeoProject $project): void
    {
        $competitor = app(SeoProjects::class)->addCompetitor($project, 'rivalhomeloans.example', 'Rival Home Loans', $this->member('marketing'));
        $ours = [];
        $theirs = [];

        foreach (self::Keywords as $phrase => [$group, $before, $after, $volume]) {
            $keyword = SeoKeyword::query()->create([
                'seo_project_id' => $project->getKey(),
                'keyword' => $phrase,
                'group' => $group,
                'location' => 'India',
                'device' => SeoDevice::Mobile,
                'target_url' => $group === 'Guides' ? 'https://www.sunrise.example/blog' : 'https://www.sunrise.example/home-loan',
                'is_active' => true,
            ]);

            for ($week = 8; $week >= 0; $week--) {
                $date = $this->date($week * 7 + 1);
                $position = max(1, (int) round($after + ($before - $after) * $week / 8) + ($week === 0 ? 0 : mt_rand(-1, 1)));
                $ours[] = ['organization_id' => TenantContext::id(), 'seo_keyword_id' => $keyword->getKey(), 'date' => $date, 'position' => $position, 'url' => $keyword->target_url, 'search_volume' => $volume, 'source' => SeoRanking::SourceImport, 'created_at' => now(), 'updated_at' => now()];
                $theirs[] = ['organization_id' => TenantContext::id(), 'seo_competitor_id' => $competitor->getKey(), 'seo_keyword_id' => $keyword->getKey(), 'date' => $date, 'position' => max(1, 9 + crc32($phrase) % 9 + mt_rand(-1, 1)), 'url' => 'https://rivalhomeloans.example/', 'created_at' => now(), 'updated_at' => now()];
            }
        }

        SeoRanking::query()->insert($ours);
        SeoCompetitorRanking::query()->insert($theirs);
    }

    private function audit(SeoProject $project): void
    {
        $pages = [
            ['/', 'Sunrise Home Loans: your home, sooner', 1, 640, 0, 420, ['FinancialService'], []],
            ['/home-loan', 'Home loans from 8.35% | Sunrise', 1, 910, 2, 510, ['FinancialProduct'], [['images_without_alt', 2]]],
            ['/loan-against-property', 'Loan against property | Sunrise', 2, 480, 0, 640, [], [['multiple_h1', 2], ['missing_canonical', null]]],
            ['/personal-loan', 'Personal loans | Sunrise', 1, 130, 0, 380, [], [['thin_content', 130], ['missing_description', null]]],
            ['/blog/first-home-checklist', 'First home checklist: 12 things to check before you sign anything at all', 1, 1450, 1, 720, ['Article'], [['title_too_long', 72], ['images_without_alt', 1]]],
            ['/offers/diwali', null, 0, 60, 0, 290, [], [['http_error', 404]]],
            ['/about', 'About us | Sunrise', 1, 390, 0, 2900, [], [['slow', 2900]]],
        ];
        $audit = $this->at($this->daysAgo(6, '12:00'), fn (): SeoAudit => SeoAudit::query()->create([
            'seo_project_id' => $project->getKey(),
            'status' => SeoAuditStatus::Queued,
            'max_pages' => 50,
            'requested_by_user_id' => $this->member('marketing')->getKey(),
        ]));
        $counts = ['error' => 0, 'warning' => 0, 'notice' => 0];

        foreach ($pages as [$path, $title, $headings, $words, $images, $speed, $types, $found]) {
            $issues = array_map(function (array $issue) use (&$counts): array {
                [$severity, $message] = SiteAuditor::Issues[$issue[0]];
                $counts[$severity]++;

                return ['code' => $issue[0], 'severity' => $severity, 'message' => str_replace(':value', (string) $issue[1], $message)];
            }, $found);

            $audit->pages()->create([
                'organization_id' => TenantContext::id(),
                'url' => 'https://www.sunrise.example'.$path,
                'status_code' => $title === null ? 404 : 200,
                'title' => $title,
                'meta_description' => $title === null || $path === '/personal-loan' ? null : 'Sample description of '.$path,
                'h1_count' => $headings,
                'canonical' => $path === '/loan-against-property' || $title === null ? null : 'https://www.sunrise.example'.$path,
                'noindex' => false,
                'word_count' => $words,
                'images_without_alt' => $images,
                'structured_data_types' => $types,
                'response_ms' => $speed,
                'issues' => $issues,
                'issues_count' => count($issues),
            ]);
        }

        $audit->forceFill([
            'status' => SeoAuditStatus::Completed,
            'pages_checked' => count($pages),
            'issues_count' => array_sum($counts),
            'score' => 78,
            'summary' => $counts,
            'started_at' => $this->daysAgo(6, '12:00'),
            'finished_at' => $this->daysAgo(6, '12:02'),
        ])->save();
    }

    private function speed(SeoProject $project): void
    {
        foreach ([[30, 41, 5200, 0.21], [2, 63, 3400, 0.08]] as [$daysAgo, $mobile, $paint, $shift]) {
            foreach ([[PageSpeedStrategy::Mobile, $mobile, 1.0], [PageSpeedStrategy::Desktop, $mobile + 25, 0.4]] as [$strategy, $score, $factor]) {
                $this->at($this->daysAgo($daysAgo, '12:30'), fn () => SeoSpeedCheck::query()->create([
                    'workspace_id' => $project->workspace_id,
                    'seo_project_id' => $project->getKey(),
                    'url' => $project->start_url,
                    'strategy' => $strategy,
                    'status' => SeoSpeedCheckStatus::Completed,
                    'performance_score' => $score,
                    'lab_lcp_ms' => (int) ($paint * $factor),
                    'lab_cls' => $shift,
                    'lab_tbt_ms' => (int) (480 * $factor),
                    'lab_fcp_ms' => (int) ($paint * $factor * 0.5),
                    'lab_speed_index_ms' => (int) ($paint * $factor * 0.9),
                    'requested_by_user_id' => $this->member('marketing')->getKey(),
                    'checked_at' => now(),
                ]));
            }
        }
    }
}
