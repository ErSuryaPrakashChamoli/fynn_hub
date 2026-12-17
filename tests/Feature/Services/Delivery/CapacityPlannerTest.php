<?php

use App\Enums\ContentStage;
use App\Enums\ContentTaskKind;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableStatus;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\ContentItem;
use App\Models\ContentTask;
use App\Models\Deliverable;
use App\Models\Department;
use App\Models\Membership;
use App\Models\ProjectTask;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Delivery\CapacityPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Asia/Kolkata'));
    $this->client = Workspace::factory()->create();
    $this->editor = User::factory()->role(UserRole::Operations)->create(['name' => 'Asha Editor']);
    Membership::query()->where('user_id', $this->editor->id)->update(['weekly_capacity_hours' => 20]);
    $this->designer = User::factory()->role(UserRole::Operations)->create(['name' => 'Dev Designer']);
    User::factory()->role(UserRole::Client)->create(['name' => 'Client Person']);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function plannedDeliverable(User $assignee, array $attributes): Deliverable
{
    return Deliverable::factory()->status(DeliverableStatus::Assigned)->create(['workspace_id' => test()->client->id, 'assigned_to_user_id' => $assignee->id, ...$attributes]);
}

it('weighs each member\'s open work by the week it is due against their weekly capacity', function () {
    plannedDeliverable($this->editor, ['kind' => DeliverableKind::Reel, 'due_on' => '2026-12-18']);
    plannedDeliverable($this->editor, ['kind' => DeliverableKind::Video, 'estimated_hours' => 10, 'due_on' => '2026-12-10']);
    plannedDeliverable($this->editor, ['kind' => DeliverableKind::SocialPost, 'due_on' => '2026-12-22']);
    plannedDeliverable($this->editor, ['kind' => DeliverableKind::Reel, 'due_on' => '2027-01-20']);
    plannedDeliverable($this->editor, ['kind' => DeliverableKind::Reel, 'due_on' => '2026-12-18', 'status' => DeliverableStatus::Approved]);
    ProjectTask::factory()->create(['assignee_user_id' => $this->editor->id, 'estimated_hours' => 8, 'due_on' => '2026-12-19']);
    ProjectTask::factory()->create(['assignee_user_id' => $this->editor->id, 'estimated_hours' => null, 'due_on' => '2026-12-23']);
    $item = ContentItem::factory()->stage(ContentStage::InProduction)->create(['workspace_id' => $this->client->id]);
    ContentTask::factory()->create(['content_item_id' => $item->id, 'kind' => ContentTaskKind::Design, 'assignee_user_id' => $this->editor->id, 'due_on' => null]);
    ContentTask::factory()->status(TaskStatus::Done)->create(['content_item_id' => $item->id, 'kind' => ContentTaskKind::Design, 'assignee_user_id' => $this->editor->id, 'due_on' => '2026-12-17']);
    $splitDeliverable = plannedDeliverable($this->editor, ['kind' => DeliverableKind::Video, 'due_on' => '2026-12-18']);
    $splitItem = ContentItem::factory()->stage(ContentStage::InProduction)->create(['workspace_id' => $this->client->id, 'deliverable_id' => $splitDeliverable->id]);
    ContentTask::factory()->create(['content_item_id' => $splitItem->id, 'kind' => ContentTaskKind::VideoEdit, 'assignee_user_id' => $this->designer->id, 'estimated_hours' => 5, 'due_on' => '2026-12-29']);

    $plan = app(CapacityPlanner::class)->ahead(4);

    expect(array_map(fn (CarbonImmutable $week): string => $week->toDateString(), $plan['weeks']))->toBe(['2026-12-14', '2026-12-21', '2026-12-28', '2027-01-04'])
        ->and($plan['rows']->pluck('name')->all())->not->toContain('Client Person');

    $editor = $plan['rows']->firstWhere('user_id', $this->editor->id);
    $designer = $plan['rows']->firstWhere('user_id', $this->designer->id);

    expect($editor)->capacity->toBe(20.0)->weeks->toBe([24.0, 2.0, 0.0, 0.0])->unscheduled->toBe(3.0)->not_estimated->toBe(1)->over_allocated->toBeTrue()
        ->and($designer)->capacity->toBe(40.0)->weeks->toBe([0.0, 0.0, 5.0, 0.0])->over_allocated->toBeFalse()
        ->and($plan['rows']->first()['user_id'])->toBe($this->editor->id);
});

it('totals each department\'s capacity and planned hours from its members, week by week', function () {
    $production = Department::factory()->create(['name' => 'Production']);
    Membership::query()->whereIn('user_id', [$this->editor->id, $this->designer->id])->update(['department_id' => $production->id]);
    $floater = User::factory()->role(UserRole::Operations)->create(['name' => 'Floater']);
    plannedDeliverable($this->editor, ['kind' => DeliverableKind::Video, 'estimated_hours' => 30, 'due_on' => '2026-12-18']);
    plannedDeliverable($this->designer, ['kind' => DeliverableKind::Video, 'estimated_hours' => 25, 'due_on' => '2026-12-18']);
    plannedDeliverable($this->designer, ['kind' => DeliverableKind::Video, 'estimated_hours' => 4, 'due_on' => null]);
    ProjectTask::factory()->create(['assignee_user_id' => $this->designer->id, 'estimated_hours' => null, 'due_on' => '2026-12-23']);
    plannedDeliverable($floater, ['kind' => DeliverableKind::Video, 'estimated_hours' => 6, 'due_on' => '2026-12-22']);

    $plan = app(CapacityPlanner::class)->ahead(4);
    $production = $plan['departments']->firstWhere('department', 'Production');

    expect($plan['rows']->firstWhere('user_id', $this->editor->id)['department'])->toBe('Production')
        ->and($plan['departments']->pluck('department')->all())->toBe(['Production', null])
        ->and($production)->toBe([
            'department' => 'Production',
            'members' => 2,
            'capacity' => 60.0,
            'weeks' => [55.0, 0.0, 0.0, 0.0],
            'unscheduled' => 4.0,
            'not_estimated' => 1,
            'over_allocated' => false,
        ])
        ->and($plan['rows']->firstWhere('user_id', $this->editor->id)['over_allocated'])->toBeTrue()
        ->and($plan['departments']->last())->toMatchArray(['members' => $plan['rows']->whereNull('department')->count(), 'weeks' => [0.0, 6.0, 0.0, 0.0]]);
});
