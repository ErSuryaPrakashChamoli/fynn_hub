<?php

namespace App\Services\Marketing;

use App\Enums\MessageChannel;
use App\Models\MessageTemplate;
use App\Services\Marketing\Sms\DltTemplates;
use App\Services\Marketing\WhatsApp\WhatsAppTemplates;

/**
 * Whether a template carries what its channel's provider needs: the DLT
 * registration of an SMS, the approval details of a WhatsApp template.
 * Email templates need neither.
 */
class TemplateRegistrations
{
    public function __construct(private DltTemplates $dlt, private WhatsAppTemplates $whatsApp) {}

    /**
     * What is missing or wrong, by form field; empty when nothing is.
     *
     * @return array<string, string>
     */
    public function problems(MessageTemplate $template): array
    {
        return match ($template->channel) {
            MessageChannel::Sms => $this->dlt->problems($template),
            MessageChannel::WhatsApp => $this->whatsApp->problems($template),
            default => [],
        };
    }

    /**
     * What stops campaigns and workflows from sending with the template
     * now: its own problems, and for WhatsApp a client without a number.
     *
     * @return list<string>
     */
    public function sendingProblems(MessageTemplate $template): array
    {
        $problems = array_values($this->problems($template));

        if ($template->channel === MessageChannel::WhatsApp) {
            $problems[] = $this->whatsApp->senderProblem($template->workspace_id);
        }

        return array_values(array_filter($problems));
    }
}
