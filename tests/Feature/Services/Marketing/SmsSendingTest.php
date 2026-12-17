<?php

use App\Enums\CampaignStatus;
use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\SmsCategory;
use App\Models\Campaign;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\DltEntity;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\MessageTemplate;
use App\Models\SmsHeader;
use App\Models\User;
use App\Models\Workflow;
use App\Providers\AppServiceProvider;
use App\Services\Marketing\CampaignManager;
use App\Services\Marketing\Drivers\DriverResult;
use App\Services\Marketing\Drivers\SmsDriver;
use App\Services\Marketing\RenderedMessage;
use App\Services\Marketing\Sms\DltMessage;
use App\Services\Marketing\Sms\SmsGateway;
use App\Services\Marketing\Sms\SmsRequest;
use App\Services\Marketing\Workflows\WorkflowManager;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 11:00', 'Asia/Kolkata'));
    $this->gateway = new class implements SmsGateway
    {
        /** @var list<SmsRequest> */
        public array $sent = [];

        public ?Throwable $failure = null;

        public function send(SmsRequest $request): DriverResult
        {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            $this->sent[] = $request;

            return DriverResult::sent('provider-'.count($this->sent));
        }
    };
    app()->instance(SmsGateway::class, $this->gateway);
    $this->entity = DltEntity::factory()->create(['entity_id' => '1101234567890123456', 'registered_links' => ['https://acme.example/offers']]);
    $this->header = SmsHeader::factory()->create(['dlt_entity_id' => $this->entity->id, 'header' => '512345']);
});

/**
 * A lead whose person said yes to SMS marketing.
 */
function smsLead(string $name, string $mobile = '9876543210'): Lead
{
    $lead = Lead::factory()->create(['contact_id' => Contact::factory()->withMobile($mobile)->create(['name' => $name])->id, 'customer_name' => $name]);
    ConsentRecord::factory()->create(['contact_id' => $lead->contact_id, 'purpose' => ConsentPurpose::Marketing, 'channel' => ConsentChannel::Sms, 'status' => ConsentStatus::Granted, 'captured_at' => now()->subDay()]);

    return $lead;
}

/**
 * A due SMS campaign with the template.
 */
function smsCampaign(MessageTemplate $template): Campaign
{
    return Campaign::factory()->create(['channel' => MessageChannel::Sms, 'message_template_id' => $template->id, 'status' => CampaignStatus::Scheduled, 'scheduled_for' => now()->subSecond()]);
}

it('sends a marketing SMS with the entity, header and template it was checked against', function () {
    $lead = smsLead('Asha Mehta');
    $template = MessageTemplate::factory()->sms($this->header)->create(['provider_template' => '1107000000000000001']);

    app(CampaignManager::class)->process(smsCampaign($template));

    expect($this->gateway->sent)->toHaveCount(1);
    $request = $this->gateway->sent[0];
    $message = MarketingMessage::query()->sole();

    expect($request)
        ->to->toBe('+919876543210')
        ->text->toBe('Hi Asha, home loans from 8.4% this month. Apply: https://acme.example/offers/apply -ACME')
        ->unicode->toBeFalse()
        ->reference->toBe((string) $message->id)
        ->and($request->dlt)->toEqual(new DltMessage('1101234567890123456', '512345', '1107000000000000001', SmsCategory::Promotional))
        ->and($message)
        ->status->toBe(MarketingMessageStatus::Sent)
        ->provider->toBe('sms')
        ->provider_message_id->toBe('provider-1')
        ->recipient->toBe('9876543210');
});

it('sends text outside the GSM alphabet as Unicode', function () {
    smsLead('Asha Mehta');
    $template = MessageTemplate::factory()->sms($this->header)->create([
        'body' => 'नमस्ते {{first_name}}, होम लोन अब 8.4% पर। -ACME',
        'dlt_text' => 'नमस्ते {#alphanumeric#}, होम लोन अब {#numeric#}.4% पर। -ACME',
    ]);

    app(CampaignManager::class)->process(smsCampaign($template));

    expect($this->gateway->sent[0])->text->toBe('नमस्ते Asha, होम लोन अब 8.4% पर। -ACME')->unicode->toBeTrue();
});

it('never sends an SMS that does not fit its DLT registration', function () {
    smsLead('Venkatanarasimharajuvaripetaramakrishnanagar Iyer');
    $template = MessageTemplate::factory()->sms($this->header)->create(['provider_template' => '1107000000000000001']);

    app(CampaignManager::class)->process(smsCampaign($template));

    expect($this->gateway->sent)->toBe([])
        ->and(MarketingMessage::query()->sole())
        ->status->toBe(MarketingMessageStatus::Failed)
        ->attempts->toBe(0)
        ->error->toBe('Not sent: the message does not fit DLT template 1107000000000000001: its fixed text differs from the registered text, or a variable holds more than its tag allows.');
});

it('never sends an SMS whose header was switched off after scheduling', function () {
    smsLead('Asha Mehta');
    $campaign = smsCampaign(MessageTemplate::factory()->sms($this->header)->create());
    $this->header->update(['is_active' => false]);

    app(CampaignManager::class)->process($campaign);

    expect($this->gateway->sent)->toBe([])
        ->and(MarketingMessage::query()->sole())->status->toBe(MarketingMessageStatus::Failed)->error->toBe('Not sent: The header 512345 is switched off.');
});

it('refuses to schedule an SMS campaign whose template is not registered on DLT', function () {
    $template = MessageTemplate::factory()->sms($this->header)->create(['dlt_text' => null]);
    $campaign = Campaign::factory()->create(['channel' => MessageChannel::Sms, 'message_template_id' => $template->id]);

    expect(fn () => app(CampaignManager::class)->schedule($campaign, null, User::factory()->create()))
        ->toThrow(ValidationException::class, 'Enter the text exactly as registered on DLT.')
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Draft);
});

it('sends SMS only to Indian mobile numbers, and retries when the provider fails', function () {
    $driver = app(SmsDriver::class);
    $message = new MarketingMessage;
    $message->id = 7;
    $content = (new RenderedMessage(null, 'Hi'))->withDlt(new DltMessage('1101234567890123456', '512345', '1107000000000000001', SmsCategory::Promotional));

    expect($driver->send($message, '447700900123', $content))->sent->toBeFalse()->retryable->toBeFalse()->error->toBe('Not sent: DLT SMS go only to Indian mobile numbers.')
        ->and($driver->send($message, '919876543210', $content)->sent)->toBeTrue()
        ->and($this->gateway->sent[0]->to)->toBe('+919876543210')
        ->and($driver->send($message, '9876543210', new RenderedMessage(null, 'Hi')))->sent->toBeFalse()->retryable->toBeFalse();

    $this->gateway->failure = new RuntimeException('Provider down');

    expect($driver->send($message, '9876543210', $content))->sent->toBeFalse()->retryable->toBeTrue()->error->toBe('RuntimeException: Provider down');
});

it('offers SMS only once a provider adapter is connected', function () {
    expect(app(SmsDriver::class)->isAvailable())->toBeTrue();

    app()->forgetInstance(SmsGateway::class);
    app()->offsetUnset(SmsGateway::class);

    expect(app(SmsDriver::class)->isAvailable())->toBeFalse();
});

it('refuses to start a workflow whose SMS template is not registered on DLT', function () {
    $template = MessageTemplate::factory()->sms($this->header)->create(['provider_template' => null]);
    $workflow = Workflow::factory()->create(['steps' => [['type' => 'send', 'message_template_id' => $template->id]]]);

    expect(app(WorkflowManager::class)->problems($workflow))->toBe(['Step 1: Enter the DLT template ID.']);
});

it('connects the provider adapter named in the configuration, and nothing else', function () {
    $adapter = get_class($this->gateway);
    $connect = function (?string $name) use ($adapter): bool {
        app()->offsetUnset(SmsGateway::class);
        config(['fynnhub.sms.gateway' => $name, 'fynnhub.sms.gateways' => ['acme' => $adapter, 'mailer' => SmsDriver::class]]);
        (new AppServiceProvider(app()))->register();

        return app()->bound(SmsGateway::class);
    };

    expect($connect(null))->toBeFalse()
        ->and($connect('unknown'))->toBeFalse()
        ->and($connect('mailer'))->toBeFalse()
        ->and($connect('acme'))->toBeTrue()
        ->and(app(SmsGateway::class))->toBeInstanceOf($adapter);
});
