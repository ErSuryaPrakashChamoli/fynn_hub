<?php

namespace App\Services\Marketing;

use App\Models\Contact;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;

/**
 * Fills a template's merge fields, such as {{first_name}}, with plain text.
 * Templates are never compiled as code: only the listed fields are
 * replaced, and the channel escapes the result (HTML for email).
 */
class TemplateRenderer
{
    /**
     * A merge field as the renderer fills it: {{first_name}}.
     */
    private const string FieldPattern = '/\{\{\s*([a-z_]+)\s*\}\}/';

    /**
     * @var array<string, string>
     */
    public const array Fields = [
        'name' => 'Full name',
        'first_name' => 'First name',
        'product' => 'Loan product of their enquiry',
        'city' => 'City',
        'reference' => 'Enquiry reference',
        'organization' => 'Your organization\'s name',
    ];

    /**
     * Merge fields a text uses that do not exist.
     *
     * @return list<string>
     */
    public static function unknownFields(?string $text): array
    {
        preg_match_all('/\{\{\s*([^}]*?)\s*\}\}/', (string) $text, $matches);

        return array_values(array_unique(array_filter($matches[1], fn (string $field): bool => ! array_key_exists($field, self::Fields))));
    }

    public function render(MessageTemplate $template, Contact $contact, ?Lead $lead, ?string $unsubscribeUrl = null): RenderedMessage
    {
        $values = $this->values($contact, $lead);

        return new RenderedMessage(
            subject: $template->subject === null ? null : Str::limit($this->fill($template->subject, $values), 200, ''),
            body: $this->fill($template->body, $values),
            unsubscribeUrl: $unsubscribeUrl,
            values: $values,
        );
    }

    /**
     * Sample values for a preview.
     */
    public function preview(MessageTemplate $template): RenderedMessage
    {
        $values = [
            'name' => 'Ananya Rao',
            'first_name' => 'Ananya',
            'product' => 'Home Loan',
            'city' => 'Pune',
            'reference' => 'FH-2026-000123',
            'organization' => TenantContext::organization()?->name ?? '',
        ];

        return new RenderedMessage(
            subject: $template->subject === null ? null : $this->fill($template->subject, $values),
            body: $this->fill($template->body, $values),
            values: $values,
        );
    }

    /**
     * The merge fields a text uses, each once, in the order they first
     * appear.
     *
     * @return list<string>
     */
    public static function fieldsIn(string $text): array
    {
        preg_match_all(self::FieldPattern, $text, $matches);

        return array_values(array_unique(array_filter($matches[1], fn (string $field): bool => array_key_exists($field, self::Fields))));
    }

    /**
     * @return array<string, string>
     */
    private function values(Contact $contact, ?Lead $lead): array
    {
        $name = trim((string) (filled($contact->name) ? $contact->name : $lead?->customer_name));

        return [
            'name' => $name,
            'first_name' => Str::before($name, ' '),
            'product' => (string) ($lead?->product?->name ?? $lead?->product_name ?? ''),
            'city' => (string) ($lead?->city ?? ''),
            'reference' => (string) ($lead?->reference ?? ''),
            'organization' => (string) (TenantContext::organization()?->name ?? ''),
        ];
    }

    /**
     * @param  array<string, string>  $values
     */
    private function fill(string $text, array $values): string
    {
        return (string) preg_replace_callback(
            self::FieldPattern,
            fn (array $match): string => $values[$match[1]] ?? $match[0],
            $text,
        );
    }
}
