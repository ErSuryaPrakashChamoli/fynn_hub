<?php

use App\Enums\UserRole;
use App\Filament\Resources\Departments\Pages\ManageDepartments;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Department;
use App\Models\Membership;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->writer = User::factory()->role(UserRole::Operations)->create(['name' => 'Writer']);
    $this->editor = User::factory()->role(UserRole::Operations)->create(['name' => 'Editor']);
    $this->actingAs($this->admin);
});

it('sets up a department with its head and members, then changes who is in it', function () {
    Livewire::test(ManageDepartments::class)
        ->callAction('create', [
            'name' => 'Content',
            'head_user_id' => $this->writer->id,
            'members' => [(string) $this->writer->id, (string) $this->editor->id],
        ])
        ->assertHasNoActionErrors();

    $department = Department::query()->sole();

    expect($department->head_user_id)->toBe($this->writer->id)
        ->and($department->memberships()->pluck('user_id')->sort()->values()->all())->toBe([$this->writer->id, $this->editor->id]);

    Livewire::test(ManageDepartments::class)
        ->mountAction(TestAction::make('edit')->table($department))
        ->assertSchemaStateSet(['members' => [(string) $this->writer->id, (string) $this->editor->id]])
        ->setActionData([
            'name' => 'Content',
            'head_user_id' => $this->writer->id,
            'members' => [(string) $this->writer->id],
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($department->memberships()->pluck('user_id')->all())->toBe([$this->writer->id]);
});

it('tells the admin why a department was not saved', function () {
    Department::factory()->create(['name' => 'Content']);

    Livewire::test(ManageDepartments::class)
        ->callAction('create', ['name' => 'content', 'members' => []])
        ->assertNotified('Not saved');

    expect(Department::query()->count())->toBe(1);
});

it('leaves the members of a deleted department in the organization, without a department', function () {
    $department = Department::factory()->create();
    Membership::query()->where('user_id', $this->writer->id)->update(['department_id' => $department->id]);

    Livewire::test(ManageDepartments::class)
        ->callAction(TestAction::make('delete')->table($department))
        ->assertHasNoActionErrors();

    expect(Department::query()->count())->toBe(0)
        ->and(Membership::query()->where('user_id', $this->writer->id)->sole())
        ->department_id->toBeNull()
        ->is_active->toBeTrue();
});

it('shows each member\'s department on the users screen', function () {
    Membership::query()->where('user_id', $this->writer->id)->update(['department_id' => Department::factory()->create(['name' => 'Content studio'])->id]);

    Livewire::test(ListUsers::class)
        ->assertTableColumnStateSet('membership_department', 'Content studio', $this->writer)
        ->assertTableColumnStateSet('membership_department', null, $this->editor);
});
