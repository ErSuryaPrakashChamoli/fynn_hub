<?php

use App\Enums\LmsMilestone;
use App\Enums\OperatingMode;
use App\Enums\ProspectStage;
use App\Enums\UserRole;
use App\Filament\Pages\Attribution;
use App\Filament\Pages\LeadRouting;
use App\Filament\Pages\Reports;
use App\Filament\Resources\AdAccounts\Pages\CreateAdAccount;
use App\Filament\Resources\CustomReports\Pages\ViewCustomReport;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Prospects\Pages\ListProspects;
use App\Filament\Resources\Prospects\Pages\ViewProspect;
use App\Filament\Resources\Prospects\Widgets\PipelineOverview;
use App\Filament\Resources\ServiceAgreements\Pages\CreateServiceAgreement;
use App\Filament\Resources\ServiceAgreements\Pages\ListServiceAgreements;
use App\Filament\Resources\ServiceAgreements\Pages\ViewServiceAgreement;
use App\Filament\Resources\Services\Pages\ManageServices;
use App\Filament\Resources\Workspaces\Pages\ViewWorkspace;
use App\Filament\Resources\Workspaces\RelationManagers\AgreementsRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\DocumentsRelationManager;
use App\Filament\Widgets\LmsProgressOverview;
use App\Models\ClientDocument;
use App\Models\CustomReport;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\Prospect;
use App\Models\Service;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Finance\BillingProfile;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Number;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->organization->update(['operating_mode' => OperatingMode::Agency, 'settings' => ['currency' => 'AED', 'billing' => ['currency' => 'USD']]]);
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());
});

/**
 * A lead asking for 250,000 whose loan of 200,000 was paid out.
 */
function disbursedLead(): Lead
{
    $lead = Lead::factory()->create(['requested_amount' => 250000, 'monthly_income' => 40000, 'lms_milestone' => LmsMilestone::Disbursed]);
    LeadLmsState::query()->create(['lead_id' => $lead->id, 'approved_amount' => 220000, 'disbursed_amount' => 200000]);

    return $lead;
}

it('shows lead and loan amounts in the organization\'s currency', function (Closure $page, array $amounts, string $locale) {
    $component = $page(disbursedLead());

    foreach ($amounts as $amount) {
        $component->assertSee(Number::currency($amount, 'AED', $locale));
    }

    $component->assertDontSee('₹');
})->with([
    'a lead' => [fn (Lead $lead): Testable => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()]), [250000, 40000, 220000, 200000], 'en'],
    'the dashboard' => [fn (): Testable => Livewire::test(LmsProgressOverview::class), [200000], 'en_IN'],
    'the lead report' => [fn (): Testable => Livewire::test(Reports::class), [200000], 'en_IN'],
    'attribution' => [function (Lead $lead): Testable {
        $lead->submissions()->create(['lead_source_id' => $lead->lead_source_id, 'external_id' => 'x-1', 'received_at' => now()]);

        return Livewire::test(Attribution::class);
    }, [200000], 'en_IN'],
    'lead routing' => [function (Lead $lead): Testable {
        $lead->lmsState->update(['assignee_lms_id' => 'E1', 'assignee_name' => 'Asha']);

        return Livewire::test(LeadRouting::class);
    }, [200000], 'en_IN'],
    'a custom report' => [fn (): Testable => Livewire::test(ViewCustomReport::class, ['record' => CustomReport::factory()->create(['metrics' => ['disbursed_amount']])->getRouteKey()])->assertSee('AED 200,000.00'), [], 'en'],
]);

it('names the currency in the list of leads and where amounts are typed in', function () {
    $lead = disbursedLead();

    Livewire::test(ListLeads::class)->assertTableColumnFormattedStateSet('requested_amount', Number::currency(250000, 'AED'), $lead)
        ->mountAction('enterLead')
        ->assertMountedActionModalSee(['Amount (AED)', 'Monthly income (AED)']);
    Livewire::test(ViewLead::class, ['record' => Lead::factory()->create()->getRouteKey()])
        ->mountAction('recordProgress')
        ->assertMountedActionModalDontSee('AED')
        ->fillForm(['milestone' => LmsMilestone::Approved->value])
        ->assertMountedActionModalSee('AED');
});

it('charges clients in the billing currency: the pipeline, the catalogue, new agreements and new documents', function () {
    $prospect = Prospect::factory()->create(['estimated_monthly_value' => 5000, 'stage' => ProspectStage::Won, 'won_at' => now()]);
    Service::factory()->create(['default_monthly_fee' => 1200]);

    Livewire::test(ViewProspect::class, ['record' => $prospect->getRouteKey()])->assertSee(Number::currency(5000, 'USD'))->assertDontSee('₹');
    Livewire::test(ListProspects::class)->removeTableFilters()->assertSee(Number::currency(5000, 'USD'));
    Livewire::test(PipelineOverview::class)->assertSee(Number::currency(5000, 'USD', precision: 0).' a month')->assertDontSee('₹');
    Livewire::test(ManageServices::class)->assertSee(Number::currency(1200, 'USD'));
    Livewire::test(CreateServiceAgreement::class)->assertSchemaStateSet(['currency' => 'USD']);
    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $prospect, 'pageClass' => ViewProspect::class])
        ->mountAction(TestAction::make('create')->table())
        ->assertSchemaStateSet(['currency' => 'USD'], 'mountedActionSchema0');
});

it('shows an agreement and a document in the currency each was made in', function () {
    $workspace = Workspace::factory()->create();
    $agreement = ServiceAgreement::factory()->create([
        'workspace_id' => $workspace->id, 'currency' => 'EUR', 'monthly_fee' => 900, 'additional_charges' => [['description' => 'Photography', 'amount' => 350]],
    ]);
    ClientDocument::factory()->create(['workspace_id' => $workspace->id, 'currency' => 'GBP', 'value' => 7000]);
    $owner = ['ownerRecord' => $workspace, 'pageClass' => ViewWorkspace::class];

    Livewire::test(ViewServiceAgreement::class, ['record' => $agreement->getRouteKey()])
        ->assertSee(Number::currency(900, 'EUR'))
        ->assertSee('Photography: '.Number::currency(350, 'EUR', precision: 0));
    Livewire::test(ListServiceAgreements::class)->assertSee(Number::currency(900, 'EUR'));
    Livewire::test(AgreementsRelationManager::class, $owner)->assertSee(Number::currency(900, 'EUR'));
    Livewire::test(DocumentsRelationManager::class, $owner)->assertSee(Number::currency(7000, 'GBP'));
});

it('expects a new ad account to report spend in the organization\'s currency', function () {
    Livewire::test(CreateAdAccount::class)->assertSchemaStateSet(['currency' => 'AED']);
});

it('bills in the organization\'s currency until billing names its own', function () {
    $this->organization->update(['settings' => ['currency' => 'AED']]);

    expect(BillingProfile::currentCurrency())->toBe('AED');
});
