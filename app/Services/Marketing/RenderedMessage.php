<?php

namespace App\Services\Marketing;

use App\Services\Marketing\Sms\DltMessage;
use App\Services\Marketing\WhatsApp\WhatsAppMessage;

/**
 * A template filled in for one person: plain text, escaped by the channel
 * that sends it, with the value each merge field took. An SMS also carries
 * the DLT registration it was checked against; a WhatsApp message the
 * approved template and the values it is sent with.
 */
final readonly class RenderedMessage
{
    /**
     * @param  array<string, string>  $links  each link in the body => the address to send it through
     * @param  array<string, string>  $values  each merge field => the value it took
     */
    public function __construct(
        public ?string $subject,
        public string $body,
        public ?string $unsubscribeUrl = null,
        public array $links = [],
        public ?DltMessage $dlt = null,
        public array $values = [],
        public ?WhatsAppMessage $whatsApp = null,
    ) {}

    /**
     * @param  array<string, string>  $links
     */
    public function withLinks(array $links): self
    {
        return new self($this->subject, $this->body, $this->unsubscribeUrl, $links, $this->dlt, $this->values, $this->whatsApp);
    }

    public function withDlt(DltMessage $dlt): self
    {
        return new self($this->subject, $this->body, $this->unsubscribeUrl, $this->links, $dlt, $this->values, $this->whatsApp);
    }

    public function withWhatsApp(WhatsAppMessage $whatsApp): self
    {
        return new self($this->subject, $this->body, $this->unsubscribeUrl, $this->links, $this->dlt, $this->values, $whatsApp);
    }
}
