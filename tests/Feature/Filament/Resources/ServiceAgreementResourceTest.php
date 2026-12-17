<?php

use App\Enums\AgreementStatus;
use App\Enums\DeliverableKind;
use App\Enums\Plan;
use App\Enums\ServiceCategory;
use App\Enums\UserRole;
use App\Filament\Resources\ServiceAgreements\Pages\CreateServiceAgreement;
use App\Filament\Resources\ServiceAgreements\Pages\EditServiceAgreement;
use App\Filament\Resources\ServiceAgreements\Pages\ViewServiceAgreement;
use App\Filament\Resources\Services\Pages\ManageServices;
use App\Models\ClientDocument;
use App\Models\Deliverable;
use App\Models\Service;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Delivery\ServiceCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create();
    $this->service = Service::factory()->create(['name' => 'Social media management']);
});

it('records an agreement and plans this month\'s deliverables at once', function () {
    $this->actingAs($this->manager);

    Livewire::test(CreateServiceAgreement::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'service_id' => $this->service->id,
            'package_name' => 'Growth',
            'status' => AgreementStatus::Active->value,
            'starts_on' => '2026-12-01',
            'monthly_fee' => 45000,
            'commitments' => [['kind' => DeliverableKind::SocialPost->value, 'quantity' => 12]],
            'reporting_frequency' => 'monthly',
            'revision_limit' => 2,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $agreement = ServiceAgreement::query()->sole();
    expect($agreement)
        ->workspace_id->toBe($this->workspace->id)
        ->created_by_user_id->toBe($this->manager->id)
        ->and(Deliverable::query()->where('service_agreement_id', $agreement->id)->where('kind', DeliverableKind::SocialPost)->count())->toBe(12)
        ->and(Deliverable::query()->where('service_agreement_id', $agreement->id)->where('kind', DeliverableKind::Report)->sole())
        ->title->toBe('Monthly client report — Dec 2026')
        ->due_on->toDateString()->toBe('2026-12-31');
});

it('refuses a contract that belongs to another client', function () {
    $otherClientsContract = ClientDocument::factory()->create(['workspace_id' => Workspace::factory()->create()->id, 'type' => 'contract']);
    $this->actingAs($this->manager);

    Livewire::test(CreateServiceAgreement::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'service_id' => $this->service->id,
            'status' => AgreementStatus::Active->value,
            'starts_on' => '2026-12-01',
            'reporting_frequency' => 'monthly',
            'client_document_id' => $otherClientsContract->id,
        ])
        ->call('create')
        ->assertHasFormErrors(['client_document_id']);

    expect(ServiceAgreement::query()->count())->toBe(0);
});

it('tops up the month when commitments rise and stops planning once ended', function () {
    $agreement = ServiceAgreement::factory()->create(['workspace_id' => $this->workspace->id, 'service_id' => $this->service->id]);
    $this->actingAs($this->manager);

    Livewire::test(EditServiceAgreement::class, ['record' => $agreement->getRouteKey()])
        ->fillForm(['commitments' => [['kind' => DeliverableKind::SocialPost->value, 'quantity' => 5]]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Deliverable::query()->where('kind', DeliverableKind::SocialPost)->count())->toBe(5)
        ->and(Deliverable::query()->where('kind', DeliverableKind::Report)->count())->toBe(1);

    Livewire::test(ViewServiceAgreement::class, ['record' => $agreement->getRouteKey()])
        ->callAction('end', data: ['ends_on' => '2026-12-31'])
        ->assertActionHidden('planMonth');

    expect($agreement->fresh()->status)->toBe(AgreementStatus::Ended);
});

it('lets the delivery team see agreements but only service managers change them', function () {
    $agreement = ServiceAgreement::factory()->create(['workspace_id' => $this->workspace->id]);
    $operations = User::factory()->role(UserRole::Operations)->create();

    $this->actingAs($operations)->get(route('filament.admin.resources.service-agreements.view', ['record' => $agreement]))->assertOk();
    $this->actingAs($operations)->get(route('filament.admin.resources.service-agreements.edit', ['record' => $agreement]))->assertForbidden();
    $this->actingAs($this->manager)->get(route('filament.admin.resources.service-agreements.edit', ['record' => $agreement]))->assertOk();
});

it('installs the standard catalogue once and keeps services with agreements', function () {
    ServiceAgreement::factory()->create(['service_id' => $this->service->id]);
    $this->actingAs($this->manager);

    Livewire::test(ManageServices::class)
        ->callAction('installStandard')
        ->assertActionHidden('installStandard');

    expect(Service::query()->count())->toBe(count(ServiceCategory::cases()))
        ->and(app(ServiceCatalogue::class)->installStandard())->toBe(0)
        ->and($this->manager->can('delete', $this->service))->toBeFalse()
        ->and($this->manager->can('delete', Service::query()->whereKeyNot($this->service->id)->first()))->toBeTrue();
});

it('is hidden from organizations whose plan has no service delivery', function () {
    $this->organization->update(['plan' => Plan::Business]);

    $this->actingAs(User::factory()->role(UserRole::Owner)->create())
        ->get(route('filament.admin.resources.service-agreements.index'))
        ->assertForbidden();
});
