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
