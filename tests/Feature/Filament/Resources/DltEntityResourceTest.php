<?php

use App\Enums\Plan;
use App\Enums\SmsCategory;
use App\Enums\UserRole;
use App\Filament\Resources\DltEntities\Pages\CreateDltEntity;
use App\Filament\Resources\DltEntities\Pages\EditDltEntity;
use App\Filament\Resources\DltEntities\Pages\ListDltEntities;
use App\Models\DltEntity;
use App\Models\MessageTemplate;
use App\Models\SmsHeader;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Platform\WorkspaceManager;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->undoRepeaterFake = Repeater::fake();
});

afterEach(function () {
    ($this->undoRepeaterFake)();
});

it('registers a client\'s DLT entity with its headers, links and call-back numbers', function () {
    $form = fn (array $data) => Livewire::actingAs($this->manager)
        ->test(CreateDltEntity::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'name' => 'Acme Finance Pvt Ltd',
            'entity_id' => '1101234567890123456',
            'registered_links' => ['https://acme.example/offers'],
            'registered_numbers' => ['18001234567'],
            'headers' => [['header' => 'acmefn', 'category' => SmsCategory::Service->value, 'is_active' => true], ['header' => '512345', 'category' => SmsCategory::Promotional->value, 'is_active' => true]],
            ...$data,
        ])
        ->call('create');

    $form(['entity_id' => 'ACME-1'])->assertHasFormErrors(['entity_id' => 'regex']);
    $form(['headers' => [['header' => 'ACME', 'category' => 'service', 'is_active' => true]]])->assertHasFormErrors(['headers.0.header' => 'regex']);
    $form(['headers' => [['header' => 'ACMEFN', 'category' => 'service', 'is_active' => true], ['header' => 'ACMEFN', 'category' => 'promotional', 'is_active' => true]]])->assertHasFormErrors(['headers.1.header']);
    $form(['headers' => []])->assertHasFormErrors(['headers' => 'min']);
    $form(['registered_links' => ['acme.example']])->assertHasFormErrors(['registered_links.0' => 'regex']);
    $form(['registered_numbers' => ['call us']])->assertHasFormErrors(['registered_numbers.0' => 'regex']);
    $form(['workspace_id' => Workspace::factory()->create(['status' => 'archived'])->id])->assertHasFormErrors(['workspace_id']);
    $form([])->assertHasNoFormErrors();

    $entity = DltEntity::query()->sole();

    expect($entity)
        ->workspace_id->toBe($this->workspace->id)
        ->registered_links->toBe(['https://acme.example/offers'])
        ->created_by_user_id->toBe($this->manager->id)
        ->and($entity->headers()->orderBy('header')->get()->map(fn (SmsHeader $header): array => [$header->header, $header->category, $header->workspace_id])->all())
        ->toBe([['512345', SmsCategory::Promotional, $this->workspace->id], ['ACMEFN', SmsCategory::Service, $this->workspace->id]]);

    $form(['entity_id' => '1101234567890123999', 'headers' => [['header' => 'ACMEFN', 'category' => 'service', 'is_active' => true]]])->assertHasFormErrors(['headers.0.header' => 'unique']);
    $form([])->assertHasFormErrors(['entity_id' => 'unique']);
});

it('switches a header off rather than removing it', function () {
    $header = SmsHeader::factory()->create(['header' => '512345']);

    $page = Livewire::actingAs($this->manager)
        ->test(EditDltEntity::class, ['record' => $header->entity->getRouteKey()])
        ->assertFormFieldExists('headers', fn (Repeater $field): bool => ! $field->isDeletable());
    $item = array_key_first($page->get('data.headers'));

    $page->set("data.headers.{$item}.is_active", false)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($header->fresh()->is_active)->toBeFalse();
});

it('keeps an entity whose headers carry templates', function () {
    $used = SmsHeader::factory()->create();
    MessageTemplate::factory()->sms($used)->create();
    $unused = DltEntity::factory()->create();

    Livewire::actingAs($this->manager)
        ->test(ListDltEntities::class)
        ->assertCanSeeTableRecords([$used->entity, $unused])
        ->assertTableColumnStateSet('headers', [$used->header.' · Promotional'], $used->entity)
        ->assertActionHidden(TestAction::make('delete')->table($used->entity))
        ->assertActionVisible(TestAction::make('delete')->table($unused));
});

it('lets analysts see registrations but not change them', function () {
    $entity = DltEntity::factory()->create();
    $analyst = User::factory()->role(UserRole::Analyst)->create();

    Livewire::actingAs($analyst)
        ->test(ListDltEntities::class)
        ->assertCanSeeTableRecords([$entity])
        ->assertActionHidden('create')
        ->assertActionHidden(TestAction::make('edit')->table($entity));

    $this->actingAs($analyst)->get(route('filament.admin.resources.dlt-entities.create'))->assertForbidden();
});

it('is closed to organizations whose plan has no marketing automation', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs(User::factory()->role(UserRole::Owner)->create())
        ->get(route('filament.admin.resources.dlt-entities.index'))
        ->assertForbidden();
});
