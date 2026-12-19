<?php

namespace Database\Seeders\Demo;

use App\Enums\AiOutcome;
use App\Enums\ReportDimension;
use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportMetric;
use App\Enums\ReportType;
use App\Models\AiUsage;
use App\Models\AnalysisNote;
use App\Models\ClientReport;
use App\Models\CustomReport;
use App\Models\ReportSchedule;
use App\Services\Analysis\AnalysisSources;
use App\Services\Clients\ClientReports;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Reports: own reports, a schedule, monthly client reports, and what the
 * writing assistant was used for.
 */
class ReportSeeder extends DemoModuleSeeder
{
    public function guide(): array
    {
        return [
            'Reports → Custom reports, Scheduled reports' => 'Two reports of your own; a weekly email schedule, switched off',
            'Clients → Monthly reports' => 'Last month\'s report published for Sunrise, a draft for GreenLeaf',
            'Marketing → Analysis notes' => 'A note written by hand, with the figures it rests on; connect an AI provider for drafts',
            'Administration → AI usage' => 'What the writing assistant was used for (sample rows)',
        ];
    }

    public function run(): void
    {
        $this->customReports();
        $this->clientReports();
        $this->analysis();
        $this->aiUsage();
    }

    private function customReports(): void
    {
        $by = $this->member('analyst');

        CustomReport::query()->create([
            'name' => 'Sunrise: sources by month',
            'dimension' => ReportDimension::Source,
            'second_dimension' => ReportDimension::Month,
            'metrics' => [ReportMetric::Leads->value, ReportMetric::Qualified->value, ReportMetric::QualifiedRate->value, ReportMetric::Disbursed->value],
            'filters' => ['workspaceId' => $this->client(self::LendingClient)->getKey()],
            'created_by_user_id' => $by->getKey(),
        ]);
        $people = CustomReport::query()->create([
            'name' => 'Relationship managers: leads to disbursals',
            'dimension' => ReportDimension::Employee,
            'metrics' => [ReportMetric::Leads->value, ReportMetric::Approved->value, ReportMetric::Disbursed->value, ReportMetric::DisbursedAmount->value],
            'filters' => [],
            'created_by_user_id' => $by->getKey(),
        ]);

        ReportSchedule::query()->create([
            'name' => 'Monday report to the owner (switched off)',
            'report' => ReportType::Custom,
            'custom_report_id' => $people->getKey(),
            'format' => ReportFormat::Excel,
            'frequency' => ReportFrequency::Weekly,
            'weekday' => 1,
            'send_hour' => 8,
            'recipient_user_ids' => [$this->member('owner')->getKey()],
            'is_active' => false,
            'created_by_user_id' => $by->getKey(),
        ]);
    }

    private function clientReports(): void
    {
        $reports = app(ClientReports::class);
        $manager = $this->member('manager');
        $lastMonth = CarbonImmutable::now(TenantContext::timezone())->startOfMonth()->subMonth();
        $prepared = CarbonImmutable::now()->min($lastMonth->addMonth()->addDays(2)->setTime(11, 0));

        $this->at($prepared, function () use ($reports, $lastMonth, $manager): void {
            $published = $reports->prepare($this->client(self::LendingClient), $lastMonth, $manager);
            $reports->saveSummary($published, "Leads held steady and more of them qualified.\n\nThe lead form campaign brought the most; search ads brought the best ones. Next month we move budget from the festive campaign to search and test a shorter form.", $manager);
            $reports->publish(ClientReport::query()->findOrFail($published->getKey()), $manager);
            $reports->prepare($this->client(self::RetailClient), $lastMonth, $manager);
        });
    }

    private function analysis(): void
    {
        $today = CarbonImmutable::today(TenantContext::timezone());
        $figures = app(AnalysisSources::class)->ads($this->client(self::LendingClient), $today->subDays(30), $today->subDay());

        AnalysisNote::query()->create([
            'workspace_id' => $figures->workspace?->getKey(),
            'kind' => $figures->kind,
            'title' => $figures->title,
            'period_from' => $figures->from?->toDateString(),
            'period_until' => $figures->until?->toDateString(),
            'figures' => $figures->tables,
            'body' => "Sample note, written by hand.\n\nCompare the cost per qualified lead, not the cost per lead: a campaign with cheap leads can be the dearer one. The figures this note is based on are kept below it.",
            'created_by_user_id' => $this->member('analyst')->getKey(),
        ]);
    }

    private function aiUsage(): void
    {
        foreach ([
            [12, 'content.copy', 'writer', AiOutcome::Succeeded, 820, 260],
            [9, 'content.copy', 'writer', AiOutcome::Succeeded, 760, 240],
            [5, 'client_report.summary', 'manager', AiOutcome::Succeeded, 1900, 420],
            [2, 'content.copy', 'writer', AiOutcome::Failed, 0, 0],
        ] as [$daysAgo, $purpose, $member, $outcome, $input, $output]) {
            $this->at($this->daysAgo($daysAgo, '12:00'), fn () => AiUsage::query()->create([
                'workspace_id' => $this->client(self::RetailClient)->getKey(),
                'user_id' => $this->member($member)->getKey(),
                'purpose' => $purpose,
                'provider' => 'demo',
                'model' => 'sample (no AI was called)',
                'outcome' => $outcome,
                'input_tokens' => $input,
                'output_tokens' => $output,
                'error' => $outcome === AiOutcome::Failed ? 'Sample: the provider did not answer.' : null,
            ]));
        }
    }
}
