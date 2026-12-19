<?php

namespace Database\Seeders\Demo;

use App\Enums\AgreementStatus;
use App\Enums\ClientDocumentType;
use App\Enums\DeliverableKind;
use App\Enums\ProjectStatus;
use App\Enums\ReportingFrequency;
use App\Enums\ServiceCategory;
use App\Enums\TaskStatus;
use App\Models\ClientDocument;
use App\Models\Deliverable;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Service;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Delivery\DeliveryPlanner;
use App\Services\Delivery\DeliveryTracker;
use App\Services\Delivery\Projects;
use App\Services\Finance\TimeTracker;
use Carbon\CarbonImmutable;

/**
 * Delivery: what each client pays for, the month's work planned from it,
 * a website project, and the time people logged.
 */
class DeliverySeeder extends DemoModuleSeeder
{
    /**
     * Who does which kind of work, and the hours one piece takes.
     *
     * @var array<string, array{string, int}>
     */
    private const array Work = [
        DeliverableKind::SocialPost->value => ['writer', 2],
        DeliverableKind::Reel->value => ['designer', 5],
        DeliverableKind::Graphic->value => ['designer', 2],
        DeliverableKind::BlogArticle->value => ['writer', 5],
        DeliverableKind::AdCampaign->value => ['marketing', 8],
        DeliverableKind::AdCreative->value => ['designer', 2],
        DeliverableKind::SeoAudit->value => ['marketing', 6],
        DeliverableKind::LandingPage->value => ['designer', 12],
        DeliverableKind::WebsiteUpdate->value => ['designer', 2],
        DeliverableKind::ReviewResponse->value => ['social', 1],
        DeliverableKind::Report->value => ['analyst', 3],
    ];

    public function guide(): array
    {
        return [
            'Clients → Service agreements' => 'What each client bought: monthly fee, quantities, limits, extra charges',
            'Clients → Deliverables' => 'Last month finished, this month under way, planned from the agreements',
            'Clients → Projects' => 'UrbanNest\'s website: milestones, tasks on a board, payments tied to milestones',
            'Clients → Timesheet' => 'Five weeks of time entries, with what each hour costs',
        ];
    }

    public function run(): void
    {
        mt_srand(9);

        $this->agreements();
        $this->deliverables();
        $project = $this->project();
        $this->time($project);
    }

    private function agreements(): void
    {
        $lending = $this->client(self::LendingClient);
        $retail = $this->client(self::RetailClient);
        $start = CarbonImmutable::parse($this->date(0))->startOfMonth()->subMonths(2)->toDateString();
        $contract = ClientDocument::query()->where('workspace_id', $lending->getKey())->where('type', ClientDocumentType::Contract)->firstOrFail();

        $this->agreement($lending, ServiceCategory::PaidAdvertising, 'Performance ads', 45000, $start, [[DeliverableKind::AdCampaign, 2], [DeliverableKind::AdCreative, 4]], [
            'ends_on' => $contract->expires_on,
            'client_document_id' => $contract->getKey(),
            'additional_charges' => [['description' => 'Extra ad creative', 'amount' => 1500]],
            'exclusions' => 'Ad spend is paid by the client directly to Meta and Google.',
        ]);
        $this->agreement($lending, ServiceCategory::Seo, 'SEO growth', 30000, $start, [[DeliverableKind::SeoAudit, 1], [DeliverableKind::BlogArticle, 2]]);
        $this->agreement($retail, ServiceCategory::SocialMediaManagement, 'Social media, standard', 38000, $start, [[DeliverableKind::SocialPost, 6], [DeliverableKind::Reel, 2]]);
        $this->agreement($retail, ServiceCategory::ReputationManagement, 'Reviews and replies', 12000, $start, [[DeliverableKind::ReviewResponse, 4]]);

        // UrbanNest's came from its accepted proposal as drafts.
        ServiceAgreement::query()->where('workspace_id', $this->client(self::NewClient)->getKey())->get()
            ->each(fn (ServiceAgreement $agreement) => $agreement->update(['status' => AgreementStatus::Active]));
    }

    /**
     * @param  list<array{DeliverableKind, int}>  $commitments
     * @param  array<string, mixed>  $more
     */
    private function agreement(Workspace $client, ServiceCategory $category, string $package, int $fee, string $startsOn, array $commitments, array $more = []): void
    {
        ServiceAgreement::query()->create([
            'workspace_id' => $client->getKey(),
            'service_id' => Service::query()->where('category', $category)->firstOrFail()->getKey(),
            'package_name' => $package,
            'status' => AgreementStatus::Active,
            'starts_on' => $startsOn,
            'monthly_fee' => $fee,
            'currency' => 'INR',
            'commitments' => array_map(fn (array $commitment): array => ['kind' => $commitment[0]->value, 'quantity' => $commitment[1]], $commitments),
            'reporting_frequency' => ReportingFrequency::Monthly,
            'response_hours' => 24,
            'turnaround_days' => 3,
            'revision_limit' => 2,
            'created_by_user_id' => $this->member('manager')->getKey(),
            ...$more,
        ]);
    }

    private function deliverables(): void
    {
        $planner = app(DeliveryPlanner::class);
        $thisMonth = CarbonImmutable::parse($this->date(0))->startOfMonth();
        $lastMonth = $thisMonth->subMonth();

        $this->at($lastMonth->setTime(5, 0), fn (): int => $planner->planAll($lastMonth));
        $planner->planAll($thisMonth);

        Deliverable::query()->orderBy('id')->each(fn (Deliverable $work) => $work->update(['estimated_hours' => self::Work[$work->kind->value][1] ?? 2]));

        foreach (Deliverable::query()->whereDate('period_start', $lastMonth->toDateString())->orderBy('id')->get() as $index => $work) {
            $this->finish($work, $lastMonth->addDays(3 + $index % 18)->setTime(6, 0), sendBack: $index === 4);
        }

        $steps = ['published', 'approved', 'completed', 'started', 'assigned', 'planned'];

        foreach (Deliverable::query()->whereDate('period_start', $thisMonth->toDateString())->orderBy('id')->get() as $index => $work) {
            $this->advance($work, $steps[$index % count($steps)]);
        }
    }

    private function finish(Deliverable $work, CarbonImmutable $startedAt, bool $sendBack): void
    {
        $tracker = app(DeliveryTracker::class);
        $person = $this->personFor($work);
        $manager = $this->member('manager');

        $this->at($startedAt, function () use ($tracker, $work, $person, $manager): void {
            $tracker->assign($work, $person, $manager);
            $tracker->start($work, $person);
        });
        $this->at($startedAt->addDays(2), fn () => $tracker->complete($work, $person));

        if ($sendBack) {
            $this->at($startedAt->addDays(3), fn () => $tracker->requestRevision($work, $manager, 'Please use the new logo and shorten the second line.'));
            $this->at($startedAt->addDays(4), fn () => $tracker->complete($work, $person));
        }

        $this->at($startedAt->addDays(5), fn () => $tracker->approve($work, $manager));
        $this->at($startedAt->addDays(6), fn () => $tracker->publish($work, $person));
    }

    private function advance(Deliverable $work, string $upTo): void
    {
        $tracker = app(DeliveryTracker::class);
        $person = $this->personFor($work);
        $manager = $this->member('manager');
        $order = ['planned', 'assigned', 'started', 'completed', 'approved', 'published'];
        $reached = array_search($upTo, $order, true);

        foreach ([
            1 => fn () => $tracker->assign($work, $person, $manager),
            2 => fn () => $tracker->start($work, $person),
            3 => fn () => $tracker->complete($work, $person),
            4 => fn () => $tracker->approve($work, $manager),
            5 => fn () => $tracker->publish($work, $person),
        ] as $step => $move) {
            if ($step <= $reached) {
                $this->at($this->daysAgo(6 - $step, '15:00'), $move);
            }
        }
    }

    private function personFor(Deliverable $work): User
    {
        return $this->member(self::Work[$work->kind->value][0] ?? 'employee');
    }

    private function project(): Project
    {
        $projects = app(Projects::class);
        $client = $this->client(self::NewClient);
        $manager = $this->member('manager');
        $designer = $this->member('designer');
        $writer = $this->member('writer');

        $project = Project::query()->create([
            'workspace_id' => $client->getKey(),
            'name' => 'UrbanNest website',
            'description' => 'A new website in six weeks: design, build, launch.',
            'status' => ProjectStatus::Planned,
            'manager_user_id' => $manager->getKey(),
            'starts_on' => $this->date(28),
            'due_on' => $this->date(-14),
            'budget' => 180000,
            'currency' => 'INR',
        ]);

        $plan = [
            ['Design approved', 14, 60000, [['Interview the client', $manager, 4, 26], ['Moodboard and two directions', $designer, 10, 20], ['Home page design', $designer, 16, 15]]],
            ['Website built', -4, 80000, [['Write the page texts', $writer, 12, 4], ['Build the pages', $designer, 30, null], ['Enquiry form and tracking', $this->member('integrations'), 6, null]]],
            ['Launch', -14, 40000, [['Speed and accessibility check', $this->member('marketing'), 4, null], ['Go live', $manager, 3, null]]],
        ];

        foreach ($plan as $position => [$name, $dueDaysAgo, $amount, $tasks]) {
            $milestone = $project->milestones()->create([
                'workspace_id' => $client->getKey(),
                'name' => $name,
                'due_on' => $this->date($dueDaysAgo),
                'amount' => $amount,
                'position' => $position + 1,
            ]);

            foreach ($tasks as $index => [$title, $person, $hours, $doneDaysAgo]) {
                $task = ProjectTask::query()->create([
                    'workspace_id' => $client->getKey(),
                    'project_id' => $project->getKey(),
                    'project_milestone_id' => $milestone->getKey(),
                    'title' => $title,
                    'status' => TaskStatus::ToDo,
                    'assignee_user_id' => $person->getKey(),
                    'due_on' => $this->date($dueDaysAgo + 1),
                    'estimated_hours' => $hours,
                    'position' => $index + 1,
                ]);

                if ($doneDaysAgo !== null) {
                    $this->at($this->daysAgo($doneDaysAgo, '17:00'), fn () => $projects->moveTask($task, TaskStatus::Done, $person));
                } elseif ($title === 'Build the pages') {
                    $this->at($this->daysAgo(4, '10:00'), fn () => $projects->moveTask($task, TaskStatus::InProgress, $person));
                }
            }

            if ($position === 0) {
                $this->at($this->daysAgo(14, '12:00'), fn () => $projects->completeMilestone($milestone, $manager));
            }
        }

        return $project;
    }

    private function time(Project $project): void
    {
        $tracker = app(TimeTracker::class);
        $lending = $this->client(self::LendingClient)->getKey();
        $retail = $this->client(self::RetailClient)->getKey();
        $new = $project->workspace_id;
        $days = [
            'writer' => [[$retail, null, 180, 'Post captions'], [$lending, null, 150, 'Blog article'], [$new, $project->getKey(), 60, 'Page texts']],
            'designer' => [[$new, $project->getKey(), 210, 'Website design'], [$retail, null, 150, 'Reel and post design'], [$lending, null, 60, 'Ad creatives']],
            'social' => [[$retail, null, 270, 'Posting, replies and creators']],
            'marketing' => [[$lending, null, 240, 'Ad campaigns and SEO'], [$new, null, 45, 'Campaign plan']],
            'manager' => [[$lending, null, 75, 'Client calls'], [$retail, null, 75, 'Client calls'], [$new, $project->getKey(), 60, 'Project meeting'], [null, null, 45, 'Team meeting']],
        ];

        for ($daysAgo = 35; $daysAgo >= 1; $daysAgo--) {
            if ($this->daysAgo($daysAgo)->isWeekend()) {
                continue;
            }

            foreach ($days as $key => $entries) {
                foreach ($entries as [$clientId, $projectId, $minutes, $description]) {
                    // Work on the website began four weeks ago.
                    if ($clientId === $new && $daysAgo > 28) {
                        continue;
                    }

                    $tracker->log($this->member($key), [
                        'workspace_id' => $clientId,
                        'project_id' => $projectId,
                        'worked_on' => $this->date($daysAgo),
                        'minutes' => $minutes + mt_rand(-2, 2) * 15,
                        'description' => $description,
                        'billable' => $clientId !== null,
                    ]);
                }
            }
        }
    }
}
