<?php

use App\Enums\AiOutcome;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Resources\AiUsages\AiUsageResource;
use App\Filament\Resources\AiUsages\Pages\ManageAiUsages;
use App\Models\AiUsage;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

it('lists every AI request with its member, outcome and tokens', function () {
    $owner = User::factory()->role(UserRole::Owner)->create();
    $member = User::factory()->role(UserRole::AccountManager)->create(['name' => 'Kavya Manager']);
    $drafted = AiUsage::factory()->create(['user_id' => $member->id, 'input_tokens' => 640, 'output_tokens' => 88]);
    $declined = AiUsage::factory()->create(['user_id' => $member->id, 'outcome' => AiOutcome::Refused, 'error' => 'The AI declined to draft this. Write it yourself.']);

    Livewire::actingAs($owner)
        ->test(ManageAiUsages::class)
        ->assertCanSeeTableRecords([$drafted, $declined])
        ->assertSee(['Kavya Manager', 'Review reply', 'claude-opus-5-5', 'Drafted', 'Declined by the AI', '640', '88'])
        ->filterTable('outcome', AiOutcome::Refused->value)
        ->assertCanSeeTableRecords([$declined])
        ->assertCanNotSeeTableRecords([$drafted]);
});

it('is open to members who manage the organization, on plans with AI drafting', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create())->get(AiUsageResource::getUrl('index'))->assertOk();
    $this->actingAs(User::factory()->role(UserRole::AccountManager)->create())->get(AiUsageResource::getUrl('index'))->assertForbidden();
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create())->get(AiUsageResource::getUrl('index'))->assertForbidden();

    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs(User::factory()->role(UserRole::Owner)->create())->get(AiUsageResource::getUrl('index'))->assertForbidden();
});
