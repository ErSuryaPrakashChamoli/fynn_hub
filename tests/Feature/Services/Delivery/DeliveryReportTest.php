<?php

use App\Enums\DeliverableStatus;
use App\Enums\UserRole;
use App\Models\Deliverable;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Delivery\DeliveryReport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
    $this->workspace = Workspace::factory()->create(['name' => 'Acme']);
    ServiceAgreement::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->designer = User::factory()->role(UserRole::Operations)->create();

    foreach ([DeliverableStatus::Approved, DeliverableStatus::Published, DeliverableStatus::Completed, DeliverableStatus::Cancelled] as $status) {
        Deliverable::factory()->status($status)->create(['workspace_id' => $this->workspace->id]);
    }

    Deliverable::factory()->status(DeliverableStatus::InProgress)->create([
        'workspace_id' => $this->workspace->id,
        'assigned_to_user_id' => $this->designer->id,
        'due_on' => '2026-12-10',
    ]);
});

it('sets what each client was promised against what was delivered', function () {
    $row = app(DeliveryReport::class)->byClient(now())->sole();

    expect($row)->toMatchArray([
        'workspace' => 'Acme',
        'committed' => 4,
        'planned' => 4,
        'in_progress' => 1,
        'awaiting_approval' => 1,
        'delivered' => 2,
        'overdue' => 1,
        'remaining' => 2,
    ]);
});

it('leaves out workspaces the member cannot see', function () {
    TenantContext::restrictToWorkspaces([Workspace::factory()->create()->id]);

    expect(app(DeliveryReport::class)->byClient(now()))->toBeEmpty();
});

it('totals each member\'s outstanding and overdue work', function () {
    expect(app(DeliveryReport::class)->workload()->sole())->toMatchArray([
        'user_id' => $this->designer->id,
        'open' => 1,
        'overdue' => 1,
        'due_soon' => 0,
    ]);
});
