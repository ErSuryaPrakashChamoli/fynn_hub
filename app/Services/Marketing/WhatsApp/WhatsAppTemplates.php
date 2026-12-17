<?php

namespace App\Services\Marketing\WhatsApp;

use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\WhatsAppParameters;
use App\Models\MessageTemplate;
use App\Models\WhatsAppNumber;
use App\Services\Marketing\RenderedMessage;
use App\Services\Marketing\TemplateRenderer;

/**
 * Messages a business starts on WhatsApp must use a template Meta
 * approved. An FLI WhatsApp template names the approved template, its
 * language and category, and holds its text with FLI merge fields where
 * the approved one has variables: named variables carry the merge field's
 * name ({{first_name}}); numbered ones are the merge fields in the order
 * they first appear ({{1}} the first, {{2}} the next different one).
 * Only the template's name, language and the variable values are sent;
 * WhatsApp shows the approved text.
 */
class WhatsAppTemplates
{
    /**
     * The longest template body WhatsApp approves.
     */
    public const int MaxBodyLength = 1024;

    /**
     * What is missing or wrong in a WhatsApp template's approval details,
     * by form field; empty when it can be sent.
     *
     * @return array<string, string>
     */
    public function problems(MessageTemplate $template): array
    {
        if ($template->channel !== MessageChannel::WhatsApp) {
            return [];
        }

        return array_filter([
            'provider_template' => match (true) {
                blank($template->provider_template) => 'Enter the template\'s name as approved in WhatsApp Manager.',
                preg_match('/^[a-z0-9_]{1,512}$/', (string) $template->provider_template) !== 1 => 'WhatsApp template names are lower-case letters, numbers and underscores, as shown in WhatsApp Manager.',
                default => null,
            },
            'whatsapp_language' => match (true) {
                blank($template->whatsapp_language) => 'Enter the language code the template was approved in, such as en, en_US or hi.',
                preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', (string) $template->whatsapp_language) !== 1 => 'Language codes are written as in WhatsApp Manager, such as en, en_US or hi.',
                default => null,
            },
            'whatsapp_category' => match (true) {
                $template->whatsapp_category === null => 'Choose the category the template was approved in.',
                ! $template->whatsapp_category->fits($template->purpose) => $template->purpose === MessagePurpose::Marketing
                    ? 'Marketing messages go only through templates approved as Marketing.'
                    : 'Messages about a person\'s own enquiry go through templates approved as Utility.',
                default => null,
            },
            'whatsapp_parameters' => $template->whatsapp_parameters === null ? 'Choose how the approved template writes its variables.' : null,
            'body' => mb_strlen($template->body) > self::MaxBodyLength ? 'WhatsApp approves template text of at most '.number_format(self::MaxBodyLength).' characters.' : null,
        ]);
    }

    /**
     * Why a client cannot send WhatsApp messages now, or null.
     */
    public function senderProblem(int $workspaceId): ?string
    {
        return $this->number($workspaceId) === null ? 'The client has no WhatsApp number connected (Marketing → WhatsApp numbers).' : null;
    }

    /**
     * The message to send for a rendered template, or why it cannot be
     * sent.
     */
    public function prepare(MessageTemplate $template, RenderedMessage $content, int $workspaceId): WhatsAppMessage|string
    {
        $problems = $this->problems($template);

        if ($problems !== []) {
            return 'Not sent: '.reset($problems);
        }

        $number = $this->number($workspaceId);

        if ($number === null) {
            return 'Not sent: the client has no WhatsApp number connected.';
        }

        $parameters = [];

        foreach (TemplateRenderer::fieldsIn($template->body) as $field) {
            $value = trim($content->values[$field] ?? '');

            if ($value === '') {
                return 'Not sent: {{'.$field.'}} is empty for this person, and WhatsApp refuses a template variable without a value.';
            }

            $parameters[] = ['name' => $template->whatsapp_parameters === WhatsAppParameters::Named ? $field : null, 'text' => $value];
        }

        return new WhatsAppMessage($number, (string) $template->provider_template, (string) $template->whatsapp_language, $parameters);
    }

    /**
     * The number a client sends from: its active one.
     */
    private function number(int $workspaceId): ?WhatsAppNumber
    {
        return WhatsAppNumber::query()->where('workspace_id', $workspaceId)->where('is_active', true)->oldest('id')->first();
    }
}
