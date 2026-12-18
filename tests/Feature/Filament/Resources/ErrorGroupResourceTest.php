<?php

use App\Enums\ErrorStatus;
use App\Enums\UserRole;
use App\Filament\Resources\ErrorGroups\ErrorGroupResource;
use App\Filament\Resources\ErrorGroups\Pages\ListErrorGroups;
use App\Filament\Resources\ErrorGroups\Pages\ViewErrorGroup;
use App\Models\ErrorGroup;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->platformAdmin()->role(UserRole::Owner)->create(['name' => 'Asha Rao']);
    $this->actingAs($this->admin);
    $this->group = ErrorGroup::factory()->create(['message' => 'Could not reach the LMS', 'occurrences' => 41, 'last_organization_id' => Organization::factory()->create(['name' => 'Sen Finance'])->id, 'trace' => "app/A.php:1 App\\A->run\napp/B.php:2 App\\B->call"]);
});

it('lists the open errors of every organization for a platform administrator', function () {
    $resolved = ErrorGroup::factory()->create(['status' => ErrorStatus::Resolved]);

    Livewire::test(ListErrorGroups::class)
        ->assertCanSeeTableRecords([$this->group])
        ->assertCanNotSeeTableRecords([$resolved])
        ->assertSeeInOrder(['RuntimeException', 'app/Services/Leads/LeadDistributor.php:120', 'Could not reach the LMS', '41'])
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$this->group, $resolved]);

    expect(ErrorGroupResource::getNavigationBadge())->toBe('1');
});

it('shows one error and lets the administrator resolve, open again and ignore it', function () {
    $page = Livewire::test(ViewErrorGroup::class, ['record' => $this->group->getRouteKey()])
        ->assertSee(['Could not reach the LMS', 'Sen Finance', 'app/A.php:1 App\\A-&gt;run', 'app/B.php:2'], escape: false)
        ->assertActionHidden('reopen')
        ->callAction('resolve')
        ->assertNotified('Error resolved')
        ->assertActionHidden('resolve')
        ->assertActionHidden('ignore');

    expect($this->group->fresh())->status->toBe(ErrorStatus::Resolved)->closed_by_user_id->toBe($this->admin->id);

    $page->callAction('reopen')->assertNotified('Error opened again')->callAction('ignore')->assertNotified('Error ignored');

    expect($this->group->fresh()->status)->toBe(ErrorStatus::Ignored)
        ->and(ErrorGroupResource::getNavigationBadge())->toBeNull();
});

it('is not for the members of an organization, its owners included', function () {
    $this->actingAs($owner = User::factory()->role(UserRole::Owner)->create());

    expect(ErrorGroupResource::canViewAny())->toBeFalse()
        ->and($owner->can('view', $this->group))->toBeFalse()
        ->and($owner->can('update', $this->group))->toBeFalse();
    $this->get(ErrorGroupResource::getUrl('index', tenant: $this->organization))->assertForbidden();
    $this->get(ErrorGroupResource::getUrl('view', ['record' => $this->group], tenant: $this->organization))->assertForbidden();
});
