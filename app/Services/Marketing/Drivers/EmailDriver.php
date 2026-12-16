<?php

namespace App\Services\Marketing\Drivers;

use App\Enums\MessageChannel;
use App\Mail\MarketingEmail;
use App\Models\MarketingMessage;
use App\Services\Marketing\RenderedMessage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Email through the platform's mailer (MAIL_* settings). Every
 * organization can send email; the sender name is the organization's.
 */
class EmailDriver implements MessageDriver
{
    public function channel(): MessageChannel
    {
        return MessageChannel::Email;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function send(MarketingMessage $message, string $address, RenderedMessage $content): DriverResult
    {
        try {
            $sent = Mail::to($address)->send(new MarketingEmail(
                subjectLine: (string) $content->subject,
                body: $content->body,
                senderName: (string) (TenantContext::organization()?->name ?? config('mail.from.name')),
                unsubscribeUrl: $content->unsubscribeUrl,
                links: $content->links,
            ));
        } catch (Throwable $exception) {
            report($exception);

            return DriverResult::failed(Str::limit(class_basename($exception).': '.$exception->getMessage(), 480, ''), retryable: true);
        }

        return DriverResult::sent($sent?->getMessageId());
    }
}
