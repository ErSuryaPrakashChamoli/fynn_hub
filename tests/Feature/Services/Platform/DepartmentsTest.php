<?php

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Services\Platform\Departments;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->departments = app(Departments::class);
    $this->admin = User::factory()->role(UserRole::Admin)->create();
    $this->writer = User::factory()->role(UserRole::Operations)->create();
    $this->designer = User::factory()->role(UserRole::Operations)->create();
});

function departmentOf(User $user): ?int
{
    return Membership::query()->where('user_id', $user->id)->sole()->department_id;
}

it('keeps each member in one department, moving them when another department takes them', function () {
    $content = $this->departments->save(null, 'Content', $this->writer->id, [$this->writer->id, $this->designer->id], $this->admin);
    $design = $this->departments->save(null, 'Design', null, [$this->designer->id], $this->admin);

    expect($content->head_user_id)->toBe($this->writer->id)
        ->and(departmentOf($this->writer))->toBe($content->id)
        ->and(departmentOf($this->designer))->toBe($design->id);

    $this->departments->save($content, 'Content and copy', $this->writer->id, [], $this->admin);

    expect(departmentOf($this->writer))->toBeNull()
        ->and(departmentOf($this->designer))->toBe($design->id)
        ->and($content->fresh()->name)->toBe('Content and copy');
});

it('refuses a department it cannot set up as asked', function (Closure $attempt, string $message) {
    Department::factory()->create(['name' => 'Content']);

    expect(fn () => $attempt->call($this))->toThrow(ValidationException::class, $message);
})->with([
    'no name' => [fn () => $this->departments->save(null, '  ', null, [], $this->admin), 'Name the department.'],
    'a name in use, in any case' => [fn () => $this->departments->save(null, 'content', null, [], $this->admin), 'There is already a department called content.'],
    'a client user as member' => [fn () => $this->departments->save(null, 'Design', null, [User::factory()->role(UserRole::Client)->create()->id], $this->admin), 'Choose active members of the team.'],
    'a deactivated user as member' => [fn () => $this->departments->save(null, 'Design', null, [User::factory()->role(UserRole::Operations)->inactive()->create()->id], $this->admin), 'Choose active members of the team.'],
    'a member of another organization' => [fn () => $this->departments->save(null, 'Design', null, [User::factory()->role(UserRole::Operations, Organization::factory()->create())->create()->id], $this->admin), 'Choose active members of the team.'],
    'a client user as head' => [fn () => $this->departments->save(null, 'Design', User::factory()->role(UserRole::Client)->create()->id, [], $this->admin), 'Choose an active member of the team as head.'],
]);

it('lets a department keep its own name when it changes', function () {
    $content = $this->departments->save(null, 'Content', null, [], $this->admin);

    $this->departments->save($content, 'Content', null, [$this->writer->id], $this->admin);

    expect(departmentOf($this->writer))->toBe($content->id);
});
