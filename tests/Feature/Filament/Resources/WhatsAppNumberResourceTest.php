<?php

use App\Enums\CampaignStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WhatsAppCategory;
use App\Enums\WhatsAppParameters;
use App\Filament\Resources\Campaigns\Pages\ViewCampaign;
use App\Filament\Resources\Campaigns\RelationManagers\MessagesRelationManager;
use App\Filament\Resources\MessageTemplates\Pages\CreateMessageTemplate;
use App\Filament\Resources\WhatsAppNumbers\Pages\ManageWhatsAppNumbers;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\WhatsAppNumber;
use App\Services\Platform\WorkspaceManager;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret']);
    $this->admin = User::factory()->role(UserRole::Admin)->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
});

it('connects a client\'s number after WhatsApp answers for it, and never shows the token', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(jsonFixture('whatsapp/phone_number', ['PHONE_NUMBER_ID' => '106540352242922', 'QUALITY' => 'GREEN', 'STATUS' => 'CONNECTED']))]);

    Livewire::actingAs($this->admin)
        ->test(ManageWhatsAppNumbers::class)
        ->callAction('connect', ['workspace_id' => $this->workspace->id, 'phone_number_id' => '106540352242922', 'business_account_id' => '102290129340398', 'access_token' => 'EAAG-secret-token'])
        ->assertHasNoActionErrors()
        ->assertNotified('Connected +91 98765 00000 (Acme Loans)');

    Livewire::actingAs($this->admin)
        ->test(ManageWhatsAppNumbers::class)
        ->assertSee(['+91 98765 00000', 'Acme Loans', 'CONNECTED', 'GREEN'])
        ->assertDontSee('EAAG-secret-token');
    expect(WhatsAppNumber::query()->sole()->access_token)->toBe('EAAG-secret-token');
});

it('shows why WhatsApp refused a number and saves nothing', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported get request.', 'type' => 'GraphMethodException', 'code' => 100]], 400)]);

    Livewire::actingAs($this->admin)
        ->test(ManageWhatsAppNumbers::class)
        ->callAction('connect', ['workspace_id' => $this->workspace->id, 'phone_number_id' => '106540352242922', 'business_account_id' => '102290129340398', 'access_token' => 'EAAG-token'])
        ->assertNotified('Not saved');

    expect(WhatsAppNumber::query()->count())->toBe(0);
});

it('lets marketing staff see the numbers but only integration managers connect or change them', function () {
    $number = WhatsAppNumber::factory()->create();
    $manager = User::factory()->role(UserRole::AccountManager)->create();
    $integrations = User::factory()->role(UserRole::IntegrationAdmin)->create();

    Livewire::actingAs($manager)
        ->test(ManageWhatsAppNumbers::class)
        ->assertOk()
        ->assertActionHidden('connect')
        ->assertActionHidden(TestAction::make('check')->table($number))
        ->assertActionHidden(TestAction::make('switchOff')->table($number));
    Livewire::actingAs($integrations)
        ->test(ManageWhatsAppNumbers::class)
        ->assertActionVisible('connect')
        ->callAction(TestAction::make('switchOff')->table($number))
        ->assertNotified();

    expect($number->fresh()->is_active)->toBeFalse();
    expect(User::factory()->role(UserRole::Client)->create()->can('viewAny', WhatsAppNumber::class))->toBeFalse()
        ->and($integrations->can('viewAny', WhatsAppNumber::class))->toBeTrue();
});

it('saves a WhatsApp template with the details it was approved with', function () {
    $form = fn (array $data) => Livewire::actingAs($this->admin)
        ->test(CreateMessageTemplate::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'June offer', 'channel' => 'whatsapp', 'purpose' => 'marketing', 'body' => 'Hi {{first_name}}, home loans from 8.4%.', ...$data])
        ->call('create');
    $approved = ['provider_template' => 'june_offer', 'whatsapp_language' => 'en_US', 'whatsapp_category' => 'marketing', 'whatsapp_parameters' => 'named'];

    $form([])->assertHasFormErrors(['provider_template' => 'required', 'whatsapp_language' => 'required', 'whatsapp_category' => 'required', 'whatsapp_parameters' => 'required']);
    $form([...$approved, 'whatsapp_category' => 'utility'])->assertHasFormErrors(['whatsapp_category']);
    $form([...$approved, 'provider_template' => 'June Offer'])->assertHasFormErrors(['provider_template']);
    $form([...$approved, 'body' => str_repeat('x', 1025)])->assertHasFormErrors(['body' => 'max']);
    $form($approved)->assertHasNoFormErrors();

    expect(MessageTemplate::query()->sole())
        ->channel->toBe(MessageChannel::WhatsApp)
        ->provider_template->toBe('june_offer')
        ->whatsapp_language->toBe('en_US')
        ->whatsapp_category->toBe(WhatsAppCategory::Marketing)
        ->whatsapp_parameters->toBe(WhatsAppParameters::Named)
        ->sms_header_id->toBeNull();
});

it('shows how many WhatsApp messages were delivered, read and replied to', function () {
    $campaign = Campaign::factory()->create(['channel' => MessageChannel::WhatsApp, 'status' => CampaignStatus::Sent, 'audience_built_at' => now(), 'recipients' => 4, 'sent' => 4]);
    $messages = collect(['FH-26-000001', 'FH-26-000002', 'FH-26-000003', 'FH-26-000004'])->map(function (string $reference) use ($campaign): MarketingMessage {
        $lead = Lead::factory()->create(['reference' => $reference, 'workspace_id' => $campaign->workspace_id]);

        return MarketingMessage::query()->create(['workspace_id' => $campaign->workspace_id, 'campaign_id' => $campaign->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'channel' => 'whatsapp', 'purpose' => 'marketing', 'status' => MarketingMessageStatus::Sent, 'sent_at' => now()]);
    });
    $messages[0]->update(['delivered_at' => now(), 'read_at' => now(), 'replied_at' => now()]);
    $messages[1]->update(['delivered_at' => now(), 'read_at' => now()]);
    $messages[2]->update(['delivered_at' => now()]);

    Livewire::actingAs($this->admin)
        ->test(ViewCampaign::class, ['record' => $campaign->getRouteKey()])
        ->assertSeeInOrder(['Delivered', '3', 'As WhatsApp reported', 'Read', '2', 'Only from people', 'Replied', '1'])
        ->assertDontSee('Clicked a link');
    Livewire::actingAs($this->admin)
        ->test(MessagesRelationManager::class, ['ownerRecord' => $campaign, 'pageClass' => ViewCampaign::class])
        ->assertTableColumnVisible('read_at')
        ->assertTableColumnHidden('first_clicked_at')
        ->assertTableColumnStateSet('replied_at', '2026-12-17 05:30:00', $messages[0])
        ->assertTableColumnStateSet('replied_at', null, $messages[1]);
});

it('is closed to organizations whose plan has no marketing automation', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs($this->admin)->get(route('filament.admin.resources.whats-app-numbers.index'))->assertForbidden();
});
