<?php

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Resources\PlanPrices\Pages\ManagePlanPrices;
use App\Filament\Resources\PlanPrices\PlanPriceResource;
use App\Models\PlanPrice;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->platformAdmin()->role(UserRole::Owner)->create());
});

it('lets a platform administrator price a plan, change the price and stop selling it', function () {
    Livewire::test(ManagePlanPrices::class)
        ->assertSee('Nobody can pay online yet. Missing: a payment provider')
        ->callAction(CreateAction::class, ['plan' => 'business', 'billing_interval' => 'yearly', 'amount' => '49999.50', 'currency' => 'INR'])
        ->assertHasNoActionErrors();

    $price = PlanPrice::query()->sole();
    expect($price)->plan->toBe(Plan::Business)->billing_interval->toBe(BillingInterval::Yearly)->amount->toBe('49999.50');

    Livewire::test(ManagePlanPrices::class)
        ->callAction(TestAction::make(EditAction::class)->table($price), ['amount' => '55000', 'currency' => 'INR'])
        ->assertHasNoActionErrors()
        ->assertSee('55,000.00');
    expect($price->fresh())->amount->toBe('55000.00')->plan->toBe(Plan::Business);

    Livewire::test(ManagePlanPrices::class)->callAction(TestAction::make(DeleteAction::class)->table($price));
    expect(PlanPrice::query()->count())->toBe(0);
});

it('refuses a price that cannot be charged', function (array $changes, string $field) {
    PlanPrice::factory()->create();

    Livewire::test(ManagePlanPrices::class)
        ->callAction(CreateAction::class, ['plan' => 'business', 'billing_interval' => 'yearly', 'amount' => '5000', 'currency' => 'INR', ...$changes])
        ->assertHasActionErrors([$field]);

    expect(PlanPrice::query()->count())->toBe(1);
})->with([
    'a second price for the same' => [['billing_interval' => 'monthly'], 'billing_interval'],
    'a trial' => [['plan' => 'trial'], 'plan'],
    'nothing' => [['amount' => '0'], 'amount'],
    'too much' => [['amount' => '10000000.01'], 'amount'],
    'an unknown currency' => [['currency' => 'XYZ'], 'currency'],
]);

it('gives another plan its own price for the same interval', function () {
    PlanPrice::factory()->create();

    Livewire::test(ManagePlanPrices::class)
        ->callAction(CreateAction::class, ['plan' => 'agency', 'billing_interval' => 'monthly', 'amount' => '15000', 'currency' => 'INR'])
        ->assertHasNoActionErrors();
});

it('is not for the members of an organization, its owners included', function () {
    $owner = User::factory()->role(UserRole::Owner)->create();
    $price = PlanPrice::factory()->create();
    $this->actingAs($owner);

    $this->get(PlanPriceResource::getUrl())->assertForbidden();
    expect($owner->can('create', PlanPrice::class))->toBeFalse()
        ->and($owner->can('update', $price))->toBeFalse()
        ->and($owner->can('delete', $price))->toBeFalse();
});
