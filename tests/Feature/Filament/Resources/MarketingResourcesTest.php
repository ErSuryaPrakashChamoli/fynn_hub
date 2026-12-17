<?php

use App\Enums\CampaignStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\Plan;
use App\Enums\SkipReason;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\AudienceSegments\Pages\CreateAudienceSegment;
use App\Filament\Resources\AudienceSegments\Pages\ViewAudienceSegment;
use App\Filament\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Resources\Campaigns\Pages\ViewCampaign;
use App\Filament\Resources\Campaigns\RelationManagers\MessagesRelationManager;
use App\Filament\Resources\MessageTemplates\Pages\CreateMessageTemplate;
use App\Filament\Resources\MessageTemplates\Pages\EditMessageTemplate;
use App\Filament\Resources\MessageTemplates\Pages\ListMessageTemplates;
use App\Jobs\ProcessCampaign;
use App\Mail\MarketingEmail;
use App\Models\AudienceSegment;
use App\Models\Campaign;
use App\Models\DltEntity;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\Membership;
use App\Models\MessageTemplate;
use App\Models\SmsHeader;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Marketing\LinkTracker;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    Queue::fake();
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
});

it('writes an email template with merge fields', function () {
    $form = fn (array $data) => Livewire::actingAs($this->manager)
        ->test(CreateMessageTemplate::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'December offer', 'channel' => 'email', 'purpose' => 'marketing', 'subject' => 'Rates for {{first_name}}', 'body' => 'Hello {{ first_name }}', ...$data])
        ->call('create');

    $form(['body' => 'Hello {{firstname}}'])->assertHasFormErrors(['body']);
    $form(['subject' => ''])->assertHasFormErrors(['subject' => 'required']);
    $form([])->assertHasNoFormErrors();
    $form(['body' => 'Another'])->assertHasFormErrors(['name']);

    expect(MessageTemplate::query()->sole())
        ->channel->toBe(MessageChannel::Email)
        ->purpose->toBe(MessagePurpose::Marketing)
        ->subject->toBe('Rates for {{first_name}}')
        ->provider_template->toBeNull()
        ->is_active->toBeTrue()
        ->created_by_user_id->toBe($this->manager->id);
});

it('needs the DLT registration for SMS, which has no subject', function () {
    $entity = DltEntity::factory()->create();
    $promotional = SmsHeader::factory()->create(['dlt_entity_id' => $entity->id, 'header' => '512345']);
    $service = SmsHeader::factory()->service()->create(['dlt_entity_id' => $entity->id]);
    $registered = ['provider_template' => '1107161234567890123', 'sms_header_id' => $promotional->id, 'dlt_text' => 'Hi {#alphanumeric#}, rates from {#numeric#}.4%. -ACME'];
    $form = fn (array $data) => Livewire::actingAs($this->manager)
        ->test(CreateMessageTemplate::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'SMS offer', 'channel' => 'sms', 'purpose' => 'marketing', 'subject' => 'Ignored', 'body' => 'Hi {{first_name}}, rates from 8.4%. -ACME', ...$data])
        ->call('create');

    Livewire::actingAs($this->manager)
        ->test(CreateMessageTemplate::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'channel' => 'sms', 'purpose' => 'marketing'])
        ->assertFormFieldExists('sms_header_id', fn (Select $field): bool => array_keys($field->getOptions()) === [$promotional->id])
        ->fillForm(['purpose' => 'service'])
        ->assertFormFieldExists('sms_header_id', fn (Select $field): bool => array_keys($field->getOptions()) === [$service->id]);

    $form([])->assertHasFormErrors(['provider_template' => 'required', 'sms_header_id' => 'required', 'dlt_text' => 'required']);
    $form([...$registered, 'body' => str_repeat('x', 1001)])->assertHasFormErrors(['body' => 'max']);
    $form([...$registered, 'sms_header_id' => $service->id])->assertHasFormErrors(['sms_header_id']);
    $form([...$registered, 'dlt_text' => 'Hi {#var#}, rates from {#var#}.4%. -ACME'])->assertHasFormErrors(['dlt_text']);
    $form([...$registered, 'body' => 'Hi {{first_name}}, rates fell. -ACME'])->assertHasFormErrors(['body']);
    $form([...$registered, 'provider_template' => 'OFFER-1'])->assertHasFormErrors(['provider_template']);
    $form($registered)->assertHasNoFormErrors();

    expect(MessageTemplate::query()->sole())
        ->subject->toBeNull()
        ->provider_template->toBe('1107161234567890123')
        ->sms_header_id->toBe($promotional->id)
        ->dlt_text->toBe('Hi {#alphanumeric#}, rates from {#numeric#}.4%. -ACME');
});

it('keeps an SMS template registered when it is changed', function () {
    $template = MessageTemplate::factory()->sms()->create();

    Livewire::actingAs($this->manager)
        ->test(EditMessageTemplate::class, ['record' => $template->getRouteKey()])
        ->fillForm(['body' => 'Hi {{first_name}}, rates fell this month. -ACME'])
        ->call('save')
        ->assertHasFormErrors(['body']);

    Livewire::actingAs($this->manager)
        ->test(EditMessageTemplate::class, ['record' => $template->getRouteKey()])
        ->fillForm(['body' => 'Hi {{name}}, home loans from 9.4% this month. Apply: https://acme.example/offers -ACME'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($template->fresh()->body)->toBe('Hi {{name}}, home loans from 9.4% this month. Apply: https://acme.example/offers -ACME');
});

it('locks a template once a campaign was scheduled with it; a copy can be changed', function () {
    $template = MessageTemplate::factory()->create(['name' => 'Rates']);
    $draft = MessageTemplate::factory()->create();
    Campaign::factory()->create(['message_template_id' => $template->id, 'status' => CampaignStatus::Scheduled, 'scheduled_for' => now()->addDay()]);
    Campaign::factory()->create(['message_template_id' => $draft->id]);

    expect($this->manager->can('update', $template))->toBeFalse()
        ->and($this->manager->can('update', $draft))->toBeTrue()
        ->and($this->manager->can('delete', $draft))->toBeFalse();
    $this->actingAs($this->manager)->get(route('filament.admin.resources.message-templates.edit', ['record' => $template]))->assertForbidden();

    Livewire::actingAs($this->manager)
        ->test(ListMessageTemplates::class)
        ->assertActionHidden(TestAction::make('edit')->table($template))
        ->assertActionHidden(TestAction::make('delete')->table($template))
        ->callAction(TestAction::make('replicate')->table($template));

    $copy = MessageTemplate::query()->where('name', 'Copy of Rates')->sole();

    expect($copy)->body->toBe($template->body)->created_by_user_id->toBe($this->manager->id)
        ->and($this->manager->can('update', $copy))->toBeTrue();
});

it('previews a template and sends a test to the team member', function () {
    $template = MessageTemplate::factory()->create();

    Livewire::actingAs($this->manager)
        ->test(ListMessageTemplates::class)
        ->mountAction(TestAction::make('preview')->table($template))
        ->assertMountedActionModalSee(['Home loan rates for Ananya', 'An unsubscribe link is added']);

    Livewire::actingAs($this->manager)
        ->test(ListMessageTemplates::class)
        ->callAction(TestAction::make('sendTest')->table($template))
        ->assertNotified('Test email sent');

    Mail::assertSent(MarketingEmail::class, fn (MarketingEmail $mail): bool => $mail->hasTo($this->manager->email));
});

it('saves an audience\'s rules and shows how many people it reaches', function () {
    Lead::factory()->count(2)->create(['quality_score' => 80, 'city' => 'Pune']);
    Lead::factory()->create(['quality_score' => 20, 'city' => 'Pune']);

    Livewire::actingAs($this->manager)
        ->test(CreateAudienceSegment::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Good Pune leads', 'rules' => ['min_quality_score' => 60, 'cities' => ['PUNE'], 'open_only' => false]])
        ->call('create')
        ->assertHasNoFormErrors();

    $segment = AudienceSegment::query()->sole();
    expect($segment->rules)->toBe(['min_quality_score' => 60, 'cities' => ['pune']]);

    Livewire::actingAs($this->manager)
        ->test(ViewAudienceSegment::class, ['record' => $segment->getRouteKey()])
        ->assertSee(['Quality score at least 60', 'City: Pune'])
        ->assertSeeInOrder(['People now', '2']);

    Livewire::actingAs($this->manager)
        ->test(CreateAudienceSegment::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Impossible', 'rules' => ['open_only' => true, 'outcomes' => ['dropped']]])
        ->call('create')
        ->assertNotified('Not saved');

    expect(AudienceSegment::query()->count())->toBe(1);
});

it('drafts a campaign from the client\'s own templates and audiences', function () {
    $template = MessageTemplate::factory()->create();
    $segment = AudienceSegment::factory()->create();
    $elsewhere = Workspace::factory()->create();
    $foreign = MessageTemplate::factory()->create(['workspace_id' => $elsewhere->id]);
    $sms = MessageTemplate::factory()->create(['channel' => MessageChannel::Sms]);
    $form = fn (array $data) => Livewire::actingAs($this->manager)
        ->test(CreateCampaign::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Diwali', 'channel' => 'email', 'purpose' => 'marketing', 'message_template_id' => $template->id, 'audience_segment_id' => $segment->id, ...$data])
        ->call('create');

    $form(['message_template_id' => $foreign->id])->assertHasFormErrors(['message_template_id']);
    $form(['message_template_id' => $sms->id])->assertHasFormErrors(['message_template_id']);
    $form(['audience_segment_id' => AudienceSegment::factory()->create(['workspace_id' => $elsewhere->id])->id])->assertHasFormErrors(['audience_segment_id']);
    $form([])->assertHasNoFormErrors();

    expect(Campaign::query()->sole())
        ->status->toBe(CampaignStatus::Draft)
        ->message_template_id->toBe($template->id)
        ->created_by_user_id->toBe($this->manager->id);
});

it('sends a draft now, after showing the audience size', function () {
    Lead::factory()->count(2)->create();
    $campaign = Campaign::factory()->create();

    Livewire::actingAs($this->manager)
        ->test(ViewCampaign::class, ['record' => $campaign->getRouteKey()])
        ->mountAction('sendNow')
        ->assertMountedActionModalSee('The audience has 2 people now.')
        ->callMountedAction()
        ->assertNotified('Sending started');

    expect($campaign->fresh())->status->toBe(CampaignStatus::Scheduled)->scheduled_by_user_id->toBe($this->manager->id);
    Queue::assertPushed(ProcessCampaign::class);
});

it('schedules a campaign in the organization\'s timezone', function () {
    $campaign = Campaign::factory()->create();
    $day = CarbonImmutable::now('Asia/Kolkata')->addDays(3)->format('Y-m-d');

    Livewire::actingAs($this->manager)
        ->test(ViewCampaign::class, ['record' => $campaign->getRouteKey()])
        ->callAction('schedule', ['scheduled_for' => "{$day} 10:00"])
        ->assertNotified('Campaign scheduled');

    expect($campaign->fresh()->scheduled_for->format('Y-m-d H:i'))->toBe(CarbonImmutable::parse("{$day} 10:00", 'Asia/Kolkata')->utc()->format('Y-m-d H:i'));
    Queue::assertNothingPushed();
});

it('explains why a draft cannot be sent', function () {
    $campaign = Campaign::factory()->create(['message_template_id' => MessageTemplate::factory()->create(['is_active' => false])->id]);

    Livewire::actingAs($this->manager)
        ->test(ViewCampaign::class, ['record' => $campaign->getRouteKey()])
        ->assertSee('Cannot be sent yet: The template is missing or switched off.')
        ->callAction('sendNow')
        ->assertNotified('Not saved');

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Draft);
});

it('only cancels a campaign once scheduled', function () {
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Scheduled, 'scheduled_for' => now()->addDay()]);

    Livewire::actingAs($this->manager)
        ->test(ViewCampaign::class, ['record' => $campaign->getRouteKey()])
        ->assertActionHidden('sendNow')
        ->assertActionHidden('schedule')
        ->assertActionHidden('edit')
        ->assertActionHidden('delete')
        ->callAction('cancel')
        ->assertNotified('Campaign cancelled');

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Cancelled);
    $this->actingAs($this->manager)->get(route('filament.admin.resources.campaigns.edit', ['record' => $campaign]))->assertForbidden();
});

it('lists who a campaign reached and why others were skipped', function () {
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Sent]);
    $lead = Lead::factory()->create(['reference' => 'FH-26-123456']);
    MarketingMessage::query()->create(['workspace_id' => $campaign->workspace_id, 'campaign_id' => $campaign->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'channel' => 'email', 'purpose' => 'marketing', 'status' => MarketingMessageStatus::Skipped, 'skip_reason' => SkipReason::FrequencyCap]);

    Livewire::actingAs($this->manager)
        ->test(MessagesRelationManager::class, ['ownerRecord' => $campaign, 'pageClass' => ViewCampaign::class])
        ->assertSee(['FH-26-123456', $lead->customer_name, 'Already messaged enough this week']);
});

it('shows who followed a link in a marketing email campaign, and when', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Sent, 'audience_built_at' => now(), 'recipients' => 2, 'sent' => 2]);
    $messages = collect(['FH-26-000001', 'FH-26-000002'])->map(function (string $reference) use ($campaign): MarketingMessage {
        $lead = Lead::factory()->create(['reference' => $reference, 'workspace_id' => $campaign->workspace_id]);

        return MarketingMessage::query()->create(['workspace_id' => $campaign->workspace_id, 'campaign_id' => $campaign->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'channel' => 'email', 'purpose' => 'marketing', 'status' => MarketingMessageStatus::Sent, 'sent_at' => now()]);
    });
    app(LinkTracker::class)->record($messages->first(), 'https://fynnedge.example/offer');

    Livewire::actingAs($this->manager)
        ->test(ViewCampaign::class, ['record' => $campaign->getRouteKey()])
        ->assertSee(['Clicked a link', '50.0 per 100 sent']);
    Livewire::actingAs($this->manager)
        ->test(MessagesRelationManager::class, ['ownerRecord' => $campaign, 'pageClass' => ViewCampaign::class])
        ->assertTableColumnStateSet('first_clicked_at', '2026-12-16 10:00:00', $messages->first())
        ->assertTableColumnStateSet('first_clicked_at', null, $messages->last());

    $campaign->update(['purpose' => MessagePurpose::Service]);

    Livewire::actingAs($this->manager)
        ->test(ViewCampaign::class, ['record' => $campaign->getRouteKey()])
        ->assertDontSee('Clicked a link');
});

it('lets analysts see campaigns but not change or send them', function () {
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $campaign = Campaign::factory()->create();

    Livewire::actingAs($analyst)
        ->test(ViewCampaign::class, ['record' => $campaign->getRouteKey()])
        ->assertActionHidden('sendNow')
        ->assertActionHidden('schedule')
        ->assertActionHidden('sendTest')
        ->assertActionHidden('edit');

    Livewire::actingAs($analyst)
        ->test(ListMessageTemplates::class)
        ->assertActionHidden(TestAction::make('sendTest')->table($campaign->template))
        ->assertActionHidden(TestAction::make('replicate')->table($campaign->template));

    $this->actingAs($analyst)->get(route('filament.admin.resources.campaigns.create'))->assertForbidden();
    $this->actingAs($analyst)->get(route('filament.admin.resources.audience-segments.create'))->assertForbidden();
});

it('shows a member limited to some clients only their campaigns', function () {
    $other = Workspace::factory()->create();
    $segment = AudienceSegment::factory()->create(['workspace_id' => $other->id]);
    $theirs = Campaign::factory()->create(['message_template_id' => MessageTemplate::factory()->create(['workspace_id' => $other->id])->id, 'audience_segment_id' => $segment->id]);
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($member);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    $this->get(route('filament.admin.resources.campaigns.view', ['record' => $theirs]))->assertNotFound();
    $this->get(route('filament.admin.resources.audience-segments.view', ['record' => $segment]))->assertNotFound();
});

it('is closed to organizations whose plan has no marketing automation', function () {
    $this->organization->update(['plan' => Plan::Trial]);
    $owner = User::factory()->role(UserRole::Owner)->create();

    foreach (['campaigns', 'message-templates', 'audience-segments'] as $resource) {
        $this->actingAs($owner)->get(route("filament.admin.resources.{$resource}.index"))->assertForbidden();
    }
});
