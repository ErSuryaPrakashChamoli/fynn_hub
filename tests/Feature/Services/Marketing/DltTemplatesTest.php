<?php

use App\Enums\MessagePurpose;
use App\Enums\SmsCategory;
use App\Models\DltEntity;
use App\Models\MessageTemplate;
use App\Models\SmsHeader;
use App\Models\Workspace;
use App\Services\Marketing\RenderedMessage;
use App\Services\Marketing\Sms\DltMessage;
use App\Services\Marketing\Sms\DltTemplates;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->dlt = app(DltTemplates::class);
    $this->entity = DltEntity::factory()->create([
        'entity_id' => '1101234567890123456',
        'registered_links' => ['https://acme.example/offers', 'acme.example/app'],
        'registered_numbers' => ['+91 98765 43210', '18001234567'],
    ]);
});

it('accepts a message that fits the registered text', function (string $registered, string $text) {
    expect($this->dlt->mismatch($registered, $text, $this->entity))->toBeNull();
})->with([
    'text' => ['Hi {#alphanumeric#}, rates from {#numeric#}% -ACME', 'Hi Asha Mehta, rates from 8% -ACME'],
    'empty text variable' => ['Hi {#alphanumeric#}, welcome -ACME', 'Hi , welcome -ACME'],
    'registered link and pages under it' => ['See {#url#} -ACME', 'See https://acme.example/offers/home-loan?src=sms -ACME'],
    'link without its scheme' => ['App: {#urlott#}', 'App: http://ACME.example/app'],
    'registered number with or without country code' => ['Call {#cbn#} -ACME', 'Call 9876543210 -ACME'],
    'toll-free number' => ['Call {#cbn#}', 'Call 18001234567'],
    'email' => ['Write to {#email#}', 'Write to help@acme.example'],
    'number tag alias and bare tags' => ['Code {#number#}, ref #alphanumeric#', 'Code 4411, ref FH-26-0001'],
    'line breaks as registered' => ["Hi {#alphanumeric#},\nrates fell", "Hi Ravi,\r\nrates fell"],
]);

it('refuses a message that does not fit the registered text', function (string $registered, string $text, string $problem) {
    expect($this->dlt->mismatch($registered, $text, $this->entity))->toContain($problem);
})->with([
    'changed fixed text' => ['Hi {#alphanumeric#}, rates from 8% -ACME', 'Hi Asha, rates from 7% -ACME', 'fixed text differs'],
    'text longer than 40 characters' => ['Hi {#alphanumeric#} -ACME', 'Hi '.str_repeat('a', 41).' -ACME', 'fixed text differs'],
    'letters in a number' => ['Rate {#numeric#}%', 'Rate 8.4%', 'fixed text differs'],
    'letters in a number alias' => ['Code {#number#}', 'Code 4a', 'fixed text differs'],
    'unregistered link' => ['See {#url#}', 'See https://evil.example/offers', 'not one of the entity\'s registered links'],
    'look-alike domain' => ['See {#url#}', 'See https://acme.example.evil.test/x', 'not one of the entity\'s registered links'],
    'sibling path' => ['See {#url#}', 'See https://acme.example/offers-fake', 'not one of the entity\'s registered links'],
    'unregistered number' => ['Call {#cbn#}', 'Call 9123456789', 'not one of the entity\'s registered call-back numbers'],
    'bad email' => ['Write to {#email#}', 'Write to help@', 'fixed text differs'],
    'invalid email' => ['Write to {#email#}', 'Write to a@b', 'is not an email address'],
]);

it('refuses untagged and unknown variables in the registered text', function () {
    expect($this->dlt->textProblem('Hi {#var#}, rates fell'))->toContain('Untagged {#var#} variables are refused')
        ->and($this->dlt->textProblem('Hi #var#'))->toContain('Untagged {#var#}')
        ->and($this->dlt->textProblem('Hi {#name#}'))->toContain('{#name#} is not a DLT variable tag')
        ->and($this->dlt->textProblem('Use #offer2026 today, {#numeric#}% off'))->toBeNull()
        ->and($this->dlt->textProblem('Code {#number#}, ref {#alphanumeric#}'))->toBeNull();
});

it('lists what an SMS template\'s registration lacks', function (Closure $change, array $problems) {
    $template = MessageTemplate::factory()->sms(SmsHeader::factory()->create(['dlt_entity_id' => $this->entity->id]))->create();
    $change($template, $this);

    expect($this->dlt->problems($template->refresh()))->toBe($problems);
})->with([
    'complete' => [fn () => null, []],
    'no header' => [fn (MessageTemplate $template) => $template->update(['sms_header_id' => null]), ['sms_header_id' => 'Choose the DLT header the template is registered under.']],
    'header switched off' => [fn (MessageTemplate $template) => $template->smsHeader->update(['is_active' => false, 'header' => 'ACMEOF']), ['sms_header_id' => 'The header ACMEOF is switched off.']],
    'header of another client' => [fn (MessageTemplate $template) => $template->smsHeader->update(['workspace_id' => Workspace::factory()->create()->id]), ['sms_header_id' => 'The header belongs to another client.']],
    'marketing through a service header' => [fn (MessageTemplate $template) => $template->smsHeader->update(['category' => SmsCategory::Service]), ['sms_header_id' => 'Marketing SMS go only through a promotional header.']],
    'service message through a promotional header' => [fn (MessageTemplate $template) => $template->update(['purpose' => MessagePurpose::Service]), ['sms_header_id' => 'Messages about a person\'s enquiry go through a service or transactional header, not a promotional one.']],
    'no template ID' => [fn (MessageTemplate $template) => $template->update(['provider_template' => null]), ['provider_template' => 'Enter the DLT template ID.']],
    'template ID not a number' => [fn (MessageTemplate $template) => $template->update(['provider_template' => 'OFFER-1']), ['provider_template' => 'The DLT template ID is the number the DLT platform gave the template.']],
    'no registered text' => [fn (MessageTemplate $template) => $template->update(['dlt_text' => ' ']), ['dlt_text' => 'Enter the text exactly as registered on DLT.']],
    'body not fitting' => [fn (MessageTemplate $template) => $template->update(['body' => 'Hi {{first_name}}, rates fell. -ACME']), ['body' => 'With sample values the message does not fit the registered text: its fixed text differs from the registered text, or a variable holds more than its tag allows.']],
]);

it('gives the registration to send a message with, or why it cannot go', function () {
    $header = SmsHeader::factory()->create(['dlt_entity_id' => $this->entity->id, 'header' => 'acmeof']);
    $template = MessageTemplate::factory()->sms($header)->create(['provider_template' => '1107000000000000001']);

    expect($this->dlt->prepare($template, new RenderedMessage(null, 'Hi Asha, home loans from 8.4% this month. Apply: https://acme.example/offers/apply -ACME')))
        ->toEqual(new DltMessage('1101234567890123456', 'ACMEOF', '1107000000000000001', SmsCategory::Promotional))
        ->and($this->dlt->prepare($template, new RenderedMessage(null, 'Hi Asha, home loans from 8.4% this month. Apply: https://other.example -ACME')))
        ->toBe('Not sent: the message does not fit DLT template 1107000000000000001: "https://other.example" is not one of the entity\'s registered links.');

    $template->update(['dlt_text' => 'Hi {#var#}']);

    expect($this->dlt->prepare($template->refresh(), new RenderedMessage(null, 'Hi Asha')))->toStartWith('Not sent: Untagged {#var#} variables are refused');
});
