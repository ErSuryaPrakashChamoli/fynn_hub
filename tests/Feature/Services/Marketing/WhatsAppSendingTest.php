<?php

use App\Enums\AlertSeverity;
use App\Enums\CampaignStatus;
use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\SkipReason;
use App\Enums\WhatsAppCategory;
use App\Enums\WhatsAppParameters;
use App\Models\Alert;
use App\Models\Campaign;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\WhatsAppNumber;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Providers\AppServiceProvider;
use App\Services\Marketing\CampaignManager;
use App\Services\Marketing\Drivers\DriverRegistry;
use App\Services\Marketing\Drivers\WhatsAppDriver;
use App\Services\Marketing\RenderedMessage;
use App\Services\Marketing\WhatsApp\CloudApiGateway;
use App\Services\Marketing\WhatsApp\WhatsAppGateway;
use App\Services\Marketing\WhatsApp\WhatsAppMessage;
use App\Services\Marketing\WhatsApp\WhatsAppTemplates;
use App\Services\Marketing\Workflows\WorkflowManager;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 11:00', 'Asia/Kolkata'));
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret', 'fynnhub.meta.graph_version' => 'v27.0']);
    $this->number = WhatsAppNumber::factory()->create(['phone_number_id' => '106540352242922', 'access_token' => 'EAAG-client-token']);
});

/**
 * A lead in Pune whose person said yes to WhatsApp marketing.
 */
function whatsAppLead(string $name, string $mobile = '9876543210', ?string $city = 'Pune'): Lead
{
    $lead = Lead::factory()->create(['contact_id' => Contact::factory()->withMobile($mobile)->create(['name' => $name])->id, 'customer_name' => $name, 'city' => $city]);
    ConsentRecord::factory()->create(['contact_id' => $lead->contact_id, 'purpose' => ConsentPurpose::Marketing, 'channel' => ConsentChannel::WhatsApp, 'status' => ConsentStatus::Granted, 'captured_at' => now()->subDay()]);

    return $lead;
}

/**
 * A due WhatsApp campaign with the template.
 */
function whatsAppCampaign(MessageTemplate $template): Campaign
{
    return Campaign::factory()->create(['channel' => MessageChannel::WhatsApp, 'purpose' => $template->purpose, 'message_template_id' => $template->id, 'status' => CampaignStatus::Scheduled, 'scheduled_for' => now()->subSecond()]);
}

/**
 * Answer every Cloud API send with the given fixture.
 *
 * @param  array<string, string>  $replace
 */
function cloudApiAnswers(string $fixture, int $status = 200, array $replace = []): void
{
    Http::fake(['graph.facebook.com/*' => Http::response(jsonFixture('whatsapp/'.$fixture, $replace), $status)]);
}

it('sends an approved template with named variables through the Cloud API', function () {
    whatsAppLead('Asha Mehta');
    cloudApiAnswers('send_accepted', replace: ['TO' => '919876543210', 'WAMID' => 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS']);

    app(CampaignManager::class)->process(whatsAppCampaign(MessageTemplate::factory()->whatsApp()->create()));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://graph.facebook.com/v27.0/106540352242922/messages?appsecret_proof='.hash_hmac('sha256', 'EAAG-client-token', 'meta-app-secret')
        && $request->hasHeader('Authorization', 'Bearer EAAG-client-token')
        && $request->data() === [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => '919876543210',
            'type' => 'template',
            'template' => [
                'name' => 'home_loan_offer',
                'language' => ['code' => 'en'],
                'components' => [[
                    'type' => 'body',
                    'parameters' => [
                        ['type' => 'text', 'parameter_name' => 'first_name', 'text' => 'Asha'],
                        ['type' => 'text', 'parameter_name' => 'city', 'text' => 'Pune'],
                    ],
                ]],
            ],
        ]);
    expect(MarketingMessage::query()->sole())
        ->status->toBe(MarketingMessageStatus::Sent)
        ->provider->toBe('whatsapp')
        ->provider_message_id->toBe('wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS')
        ->recipient->toBe('9876543210');
});

it('fills numbered variables in the order the merge fields first appear, each once', function () {
    whatsAppLead('Asha Mehta');
    cloudApiAnswers('send_accepted', replace: ['TO' => '919876543210', 'WAMID' => 'wamid.1']);
    $template = MessageTemplate::factory()->whatsApp()->create([
        'body' => 'Hi {{first_name}}, your {{product}} offer for {{city}} is ready, {{first_name}}.',
        'whatsapp_parameters' => WhatsAppParameters::Positional,
    ]);
    Lead::query()->update(['product_name' => 'Home Loan']);

    app(CampaignManager::class)->process(whatsAppCampaign($template));

    Http::assertSent(fn (Request $request): bool => $request['template']['components'][0]['parameters'] === [
        ['type' => 'text', 'text' => 'Asha'],
        ['type' => 'text', 'text' => 'Home Loan'],
        ['type' => 'text', 'text' => 'Pune'],
    ]);
});

it('sends a template without variables without any components', function () {
    whatsAppLead('Asha Mehta');
    cloudApiAnswers('send_accepted', replace: ['TO' => '919876543210', 'WAMID' => 'wamid.1']);

    app(CampaignManager::class)->process(whatsAppCampaign(MessageTemplate::factory()->whatsApp()->create(['body' => 'Home loans from 8.4% this month.'])));

    Http::assertSent(fn (Request $request): bool => $request['template'] === ['name' => 'home_loan_offer', 'language' => ['code' => 'en']]);
});

it('never sends a template whose variable would be empty for the person', function () {
    whatsAppLead('Asha Mehta', city: null);
    Http::fake();

    app(CampaignManager::class)->process(whatsAppCampaign(MessageTemplate::factory()->whatsApp()->create()));

    Http::assertNothingSent();
    expect(MarketingMessage::query()->sole())
        ->status->toBe(MarketingMessageStatus::Failed)
        ->attempts->toBe(0)
        ->error->toBe('Not sent: {{city}} is empty for this person, and WhatsApp refuses a template variable without a value.');
});

it('never sends for a client without an active number of its own', function () {
    whatsAppLead('Asha Mehta');
    Http::fake();
    $this->number->update(['workspace_id' => Workspace::factory()->create(['organization_id' => $this->organization->id])->id]);
    WhatsAppNumber::factory()->inactive()->create();
    $campaign = whatsAppCampaign(MessageTemplate::factory()->whatsApp()->create());

    expect(app(CampaignManager::class)->problems($campaign))->toBe(['The client has no WhatsApp number connected (Marketing → WhatsApp numbers).']);

    app(CampaignManager::class)->process($campaign);

    Http::assertNothingSent();
    expect(MarketingMessage::query()->sole())->status->toBe(MarketingMessageStatus::Failed)->error->toBe('Not sent: the client has no WhatsApp number connected.');
});

it('never sends a template whose approval details became incomplete after scheduling', function () {
    whatsAppLead('Asha Mehta');
    Http::fake();
    $template = MessageTemplate::factory()->whatsApp()->create();
    $campaign = whatsAppCampaign($template);
    $template->update(['whatsapp_category' => WhatsAppCategory::Utility]);

    app(CampaignManager::class)->process($campaign);

    Http::assertNothingSent();
    expect(MarketingMessage::query()->sole())->status->toBe(MarketingMessageStatus::Failed)->error->toBe('Not sent: Marketing messages go only through templates approved as Marketing.');
});

it('retries what WhatsApp reports as temporary and gives up on the rest', function (int $status, ?string $code, bool $transient, MarketingMessageStatus $expected, ?string $error) {
    whatsAppLead('Asha Mehta');
    cloudApiAnswers('send_error', $status, ['CODE' => $code ?? 'null', 'MESSAGE' => '(#'.$code.') Something happened', 'DETAILS' => 'Details from Meta', 'TRANSIENT' => $transient ? 'true' : 'false']);

    app(CampaignManager::class)->process(whatsAppCampaign(MessageTemplate::factory()->whatsApp()->create()));

    expect(MarketingMessage::query()->sole())
        ->status->toBe($expected)
        ->attempts->toBe(1)
        ->error->toBe($error);
})->with([
    'throughput limit' => [400, '130429', false, MarketingMessageStatus::Queued, 'WhatsApp refused the message (130429): Details from Meta'],
    'marked transient' => [400, '100', true, MarketingMessageStatus::Queued, 'WhatsApp refused the message (100): Details from Meta'],
    'server error' => [503, '1', false, MarketingMessageStatus::Queued, 'WhatsApp refused the message (1): Details from Meta'],
    'template not found' => [404, '132001', false, MarketingMessageStatus::Failed, 'WhatsApp refused the message (132001): Details from Meta'],
    'parameter mismatch' => [400, '132000', false, MarketingMessageStatus::Failed, 'WhatsApp refused the message (132000): Details from Meta'],
]);

it('retries when Meta cannot be reached', function () {
    whatsAppLead('Asha Mehta');
    Http::fake(fn () => throw new ConnectionException('Connection timed out'));

    app(CampaignManager::class)->process(whatsAppCampaign(MessageTemplate::factory()->whatsApp()->create()));

    expect(MarketingMessage::query()->sole())->status->toBe(MarketingMessageStatus::Queued)->error->toBe('Could not reach Meta: Connection timed out');
});

it('records the person\'s opt-out when WhatsApp says they stopped marketing messages', function () {
    $lead = whatsAppLead('Asha Mehta');
    cloudApiAnswers('send_error', 400, ['CODE' => '131050', 'MESSAGE' => 'Unable to deliver the message', 'DETAILS' => 'User has stopped receiving marketing messages', 'TRANSIENT' => 'false']);
    $template = MessageTemplate::factory()->whatsApp()->create();

    app(CampaignManager::class)->process(whatsAppCampaign($template));

    $message = MarketingMessage::query()->sole();
    expect($message)->status->toBe(MarketingMessageStatus::Failed)
        ->and(ConsentRecord::query()->where('source', ConsentSource::ChannelOptOut)->sole())
        ->contact_id->toBe($lead->contact_id)
        ->lead_id->toBe($lead->id)
        ->channel->toBe(ConsentChannel::WhatsApp)
        ->status->toBe(ConsentStatus::Withdrawn)
        ->evidence->toBe(['marketing_message_id' => $message->id]);

    app(CampaignManager::class)->process(whatsAppCampaign($template));

    expect(MarketingMessage::query()->latest('id')->first())->status->toBe(MarketingMessageStatus::Skipped)->skip_reason->toBe(SkipReason::Refused);
    Http::assertSentCount(1);
});

it('stops retrying and raises a critical alert when the access token is not valid', function () {
    whatsAppLead('Asha Mehta');
    cloudApiAnswers('send_error', 401, ['CODE' => '190', 'MESSAGE' => 'Error validating access token: Session has expired', 'DETAILS' => 'Session has expired', 'TRANSIENT' => 'false']);

    app(CampaignManager::class)->process(whatsAppCampaign(MessageTemplate::factory()->whatsApp()->create()));

    expect(MarketingMessage::query()->sole())->status->toBe(MarketingMessageStatus::Failed)
        ->and(Alert::query()->sole())
        ->key->toBe('whatsapp.token_invalid.'.$this->number->id)
        ->severity->toBe(AlertSeverity::Critical);
});

it('keeps a message sent when Meta accepts it without an ID', function () {
    whatsAppLead('Asha Mehta');
    Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp'])]);

    app(CampaignManager::class)->process(whatsAppCampaign(MessageTemplate::factory()->whatsApp()->create()));

    expect(MarketingMessage::query()->sole())->status->toBe(MarketingMessageStatus::Sent)->provider_message_id->toBeNull();
});

it('sends WhatsApp only to Indian mobile numbers and only with an approved template', function () {
    Http::fake();
    $driver = app(WhatsAppDriver::class);
    $message = new MarketingMessage;
    $message->id = 7;
    $content = (new RenderedMessage(null, 'Hi'))->withWhatsApp(new WhatsAppMessage($this->number, 'home_loan_offer', 'en', []));

    expect($driver->send($message, '447700900123', $content))->sent->toBeFalse()->retryable->toBeFalse()->error->toBe('Not sent: WhatsApp messages go only to Indian mobile numbers.')
        ->and($driver->send($message, '9876543210', new RenderedMessage(null, 'Hi')))->sent->toBeFalse()->retryable->toBeFalse()->error->toBe('Not sent: the message was not matched to an approved WhatsApp template.');
    Http::assertNothingSent();
});

it('offers WhatsApp once the Meta app is configured and a number is active', function () {
    expect(app(DriverRegistry::class)->for(MessageChannel::WhatsApp))->toBeInstanceOf(WhatsAppDriver::class);

    $this->number->update(['is_active' => false]);
    expect(app(DriverRegistry::class)->for(MessageChannel::WhatsApp))->toBeNull();

    $this->number->update(['is_active' => true]);
    config(['fynnhub.meta.app_secret' => null]);
    expect(app(DriverRegistry::class)->for(MessageChannel::WhatsApp))->toBeNull();
});

it('connects the WhatsApp gateway named in the configuration, the Cloud API by default', function () {
    $connect = function (?string $name): bool {
        app()->offsetUnset(WhatsAppGateway::class);
        config(['fynnhub.whatsapp.gateway' => $name, 'fynnhub.whatsapp.gateways' => ['cloud_api' => CloudApiGateway::class, 'mailer' => WhatsAppDriver::class]]);
        (new AppServiceProvider(app()))->register();

        return app()->bound(WhatsAppGateway::class);
    };

    expect($connect('unknown'))->toBeFalse()
        ->and($connect('mailer'))->toBeFalse()
        ->and($connect('cloud_api'))->toBeTrue()
        ->and(app(WhatsAppGateway::class))->toBeInstanceOf(CloudApiGateway::class);
});

it('checks a WhatsApp template\'s approval details', function (array $attributes, array $expected) {
    $template = MessageTemplate::factory()->whatsApp()->make($attributes);

    expect(app(WhatsAppTemplates::class)->problems($template))->toBe($expected);
})->with([
    'complete' => [[], []],
    'no name' => [['provider_template' => null], ['provider_template' => 'Enter the template\'s name as approved in WhatsApp Manager.']],
    'name as displayed' => [['provider_template' => 'Home Loan Offer'], ['provider_template' => 'WhatsApp template names are lower-case letters, numbers and underscores, as shown in WhatsApp Manager.']],
    'no language' => [['whatsapp_language' => null], ['whatsapp_language' => 'Enter the language code the template was approved in, such as en, en_US or hi.']],
    'language name' => [['whatsapp_language' => 'English'], ['whatsapp_language' => 'Language codes are written as in WhatsApp Manager, such as en, en_US or hi.']],
    'regional language' => [['whatsapp_language' => 'en_US'], []],
    'no category' => [['whatsapp_category' => null], ['whatsapp_category' => 'Choose the category the template was approved in.']],
    'marketing through utility' => [['whatsapp_category' => WhatsAppCategory::Utility], ['whatsapp_category' => 'Marketing messages go only through templates approved as Marketing.']],
    'service through marketing' => [['purpose' => MessagePurpose::Service], ['whatsapp_category' => 'Messages about a person\'s own enquiry go through templates approved as Utility.']],
    'service through utility' => [['purpose' => MessagePurpose::Service, 'whatsapp_category' => WhatsAppCategory::Utility], []],
    'no variable style' => [['whatsapp_parameters' => null], ['whatsapp_parameters' => 'Choose how the approved template writes its variables.']],
    'body too long' => [['body' => str_repeat('a', 1025)], ['body' => 'WhatsApp approves template text of at most 1,024 characters.']],
    'longest body' => [['body' => str_repeat('a', 1024)], []],
]);

it('refuses to schedule a WhatsApp campaign or start a workflow with an incomplete template', function () {
    $template = MessageTemplate::factory()->whatsApp()->create(['whatsapp_language' => null]);
    $campaign = Campaign::factory()->create(['channel' => MessageChannel::WhatsApp, 'message_template_id' => $template->id]);
    $workflow = Workflow::factory()->create(['steps' => [['type' => 'send', 'message_template_id' => $template->id]]]);

    expect(fn () => app(CampaignManager::class)->schedule($campaign, null, User::factory()->create()))
        ->toThrow(ValidationException::class, 'Enter the language code the template was approved in, such as en, en_US or hi.')
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Draft)
        ->and(app(WorkflowManager::class)->problems($workflow))->toBe(['Step 1: Enter the language code the template was approved in, such as en, en_US or hi.']);

    $template->update(['whatsapp_language' => 'en']);
    $this->number->update(['workspace_id' => Workspace::factory()->create(['organization_id' => $this->organization->id])->id]);

    expect(app(WorkflowManager::class)->problems($workflow))->toBe(['Step 1: The client has no WhatsApp number connected (Marketing → WhatsApp numbers).']);
});
