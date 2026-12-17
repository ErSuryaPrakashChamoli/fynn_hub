<?php

namespace App\Services\Marketing;

use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Models\MarketingMessage;
use App\Models\MessageTemplate;
use App\Services\Marketing\Drivers\DriverRegistry;
use App\Services\Marketing\Sms\DltTemplates;
use App\Services\Marketing\WhatsApp\WhatsAppTemplates;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

/**
 * Sends one queued message: the rules are checked again (consent may have
 * changed since the campaign started), an SMS is checked against its DLT
 * registration (never sent when it does not fit) and a WhatsApp message
 * matched to its approved template, then the driver sends it. One
 * person's messages are sent one at a time, so two campaigns cannot both
 * pass the weekly cap check.
 */
class MessageSender
{
    public function __construct(
        private SendingRules $rules,
        private TemplateRenderer $renderer,
        private DriverRegistry $drivers,
        private LinkTracker $links,
        private DltTemplates $dlt,
        private WhatsAppTemplates $whatsApp,
    ) {}

    public function send(MarketingMessage $message, MessageTemplate $template): MarketingMessage
    {
        return Cache::lock('marketing:contact:'.$message->contact_id, 30)->block(10, function () use ($message, $template): MarketingMessage {
            $message->refresh();

            if ($message->status !== MarketingMessageStatus::Queued) {
                return $message;
            }

            $contact = $message->contact;
            $reason = $contact === null ? null : $this->rules->skipReason($contact, $message->channel, $message->purpose, $message->getKey());

            if ($contact === null || $reason !== null) {
                $message->forceFill(['status' => MarketingMessageStatus::Skipped, 'skip_reason' => $reason])->save();

                return $message;
            }

            $driver = $this->drivers->for($message->channel);

            if ($driver === null) {
                $message->forceFill(['status' => MarketingMessageStatus::Failed, 'error' => 'No '.$message->channel->getLabel().' provider is connected.'])->save();

                return $message;
            }

            $address = (string) $this->rules->address($contact, $message->channel);
            $content = $this->renderer->render($template, $contact, $message->lead, $this->unsubscribeUrl($message));

            if ($message->purpose === MessagePurpose::Marketing && $message->channel === MessageChannel::Email) {
                $content = $content->withLinks($this->links->links($message, $content->body));
            }

            if ($message->channel === MessageChannel::Sms) {
                $registration = $this->dlt->prepare($template, $content);

                if (is_string($registration)) {
                    $message->forceFill(['status' => MarketingMessageStatus::Failed, 'error' => $registration])->save();

                    return $message;
                }

                $content = $content->withDlt($registration);
            }

            if ($message->channel === MessageChannel::WhatsApp) {
                $approved = $this->whatsApp->prepare($template, $content, $message->workspace_id);

                if (is_string($approved)) {
                    $message->forceFill(['status' => MarketingMessageStatus::Failed, 'error' => $approved])->save();

                    return $message;
                }

                $content = $content->withWhatsApp($approved);
            }

            $result = $driver->send($message, $address, $content);
            $attempts = $message->attempts + 1;

            if ($result->sent) {
                $message->forceFill([
                    'status' => MarketingMessageStatus::Sent,
                    'recipient' => $address,
                    'provider' => $driver->channel()->value,
                    'provider_message_id' => $result->providerMessageId,
                    'attempts' => $attempts,
                    'error' => null,
                    'sent_at' => now(),
                ])->save();

                return $message;
            }

            $retry = $result->retryable && $attempts < (int) config('fynnhub.marketing.max_attempts');

            $message->forceFill([
                'status' => $retry ? MarketingMessageStatus::Queued : MarketingMessageStatus::Failed,
                'attempts' => $attempts,
                'error' => $result->error,
                'not_before' => $retry ? now()->addMinutes(5 * $attempts) : $message->not_before,
            ])->save();

            return $message;
        });
    }

    /**
     * Marketing messages carry an unsubscribe link; service messages about
     * the person's own enquiry do not.
     */
    private function unsubscribeUrl(MarketingMessage $message): ?string
    {
        return $message->purpose === MessagePurpose::Marketing
            ? URL::signedRoute('marketing.unsubscribe', ['message' => $message->getKey()])
            : null;
    }
}
