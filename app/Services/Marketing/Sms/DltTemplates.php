<?php

namespace App\Services\Marketing\Sms;

use App\Enums\DltVariable;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Models\DltEntity;
use App\Models\MessageTemplate;
use App\Services\Marketing\RenderedMessage;
use App\Services\Marketing\TemplateRenderer;
use Illuminate\Support\Str;

/**
 * Indian commercial SMS must match a content template registered on DLT
 * under the sender's header, or the operator drops it. An SMS template
 * names its header and keeps its DLT template ID and the text as
 * registered; every message is checked against that text before it is
 * sent: fixed text exactly, each tagged variable by what TRAI allows it to
 * hold (direction of 18 November 2025: links and call-back numbers only
 * those the entity registered, alphanumeric text up to 40 characters).
 */
class DltTemplates
{
    /**
     * Variables written as {#tag#}, or as #tag# for the tags TRAI names.
     */
    private const string VariablePattern = '/\{#([^#{}]*)#\}|(?<![\w#])#(number|numeric|url|urlott|cbn|email|alphanumeric|var)#(?![\w#])/i';

    public function __construct(private TemplateRenderer $renderer) {}

    /**
     * What is missing or wrong in an SMS template's registration, by form
     * field; empty when it can be sent.
     *
     * @return array<string, string>
     */
    public function problems(MessageTemplate $template): array
    {
        if ($template->channel !== MessageChannel::Sms) {
            return [];
        }

        $header = $template->smsHeader;
        $problems = array_filter([
            'sms_header_id' => match (true) {
                $header === null => 'Choose the DLT header the template is registered under.',
                $header->workspace_id !== $template->workspace_id => 'The header belongs to another client.',
                ! $header->is_active => "The header {$header->header} is switched off.",
                ! $header->category->fits($template->purpose) => $template->purpose === MessagePurpose::Marketing
                    ? 'Marketing SMS go only through a promotional header.'
                    : 'Messages about a person\'s enquiry go through a service or transactional header, not a promotional one.',
                default => null,
            },
            'provider_template' => match (true) {
                blank($template->provider_template) => 'Enter the DLT template ID.',
                preg_match('/^[0-9]{10,30}$/', (string) $template->provider_template) !== 1 => 'The DLT template ID is the number the DLT platform gave the template.',
                default => null,
            },
            'dlt_text' => blank($template->dlt_text) ? 'Enter the text exactly as registered on DLT.' : $this->textProblem((string) $template->dlt_text),
        ]);

        if ($problems === [] && $header !== null) {
            $sample = $this->mismatch((string) $template->dlt_text, $this->renderer->preview($template)->body, $header->entity);

            if ($sample !== null) {
                $problems['body'] = 'With sample values the message does not fit the registered text: '.$sample;
            }
        }

        return $problems;
    }

    /**
     * The registration to send a rendered message with, or why it cannot
     * be sent.
     */
    public function prepare(MessageTemplate $template, RenderedMessage $content): DltMessage|string
    {
        $problems = array_diff_key($this->problems($template), ['body' => true]);

        if ($problems !== []) {
            return 'Not sent: '.reset($problems);
        }

        $header = $template->smsHeader;
        $mismatch = $this->mismatch((string) $template->dlt_text, $content->body, $header->entity);

        if ($mismatch !== null) {
            return "Not sent: the message does not fit DLT template {$template->provider_template}: {$mismatch}";
        }

        return new DltMessage((string) $header->entity->entity_id, $header->header, (string) $template->provider_template, $header->category);
    }

    /**
     * Why a text does not fit the registered one, or null when it does.
     */
    public function mismatch(string $registered, string $text, ?DltEntity $entity): ?string
    {
        $segments = $this->segments($registered);
        $variables = array_values(array_filter($segments, fn (string|DltVariable $segment): bool => $segment instanceof DltVariable));
        $pattern = implode('', array_map(
            fn (string|DltVariable $segment): string => $segment instanceof DltVariable ? '('.$segment->pattern().')' : preg_quote($segment, '/'),
            $segments,
        ));

        if (preg_match('/^'.$pattern.'$/u', $this->normalise($text), $values) !== 1) {
            return 'its fixed text differs from the registered text, or a variable holds more than its tag allows.';
        }

        foreach ($variables as $index => $variable) {
            $value = $values[$index + 1];
            $problem = match ($variable) {
                DltVariable::Url, DltVariable::AppLink => $this->isRegisteredLink($value, $entity) ? null : "\"{$value}\" is not one of the entity's registered links.",
                DltVariable::CallbackNumber => $this->isRegisteredNumber($value, $entity) ? null : "{$value} is not one of the entity's registered call-back numbers.",
                DltVariable::Email => filter_var($value, FILTER_VALIDATE_EMAIL) === false ? "\"{$value}\" is not an email address." : null,
                default => null,
            };

            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * Why the registered text cannot be used, or null.
     */
    public function textProblem(string $registered): ?string
    {
        preg_match_all(self::VariablePattern, $registered, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $tag = mb_strtolower($match[1] !== '' ? $match[1] : ($match[2] ?? ''));

            if ($tag === 'var') {
                return 'Untagged {#var#} variables are refused by the operators since TRAI\'s direction of 18 November 2025: tag each one as {#alphanumeric#}, {#numeric#}, {#url#}, {#urlott#}, {#cbn#} or {#email#}, as re-registered on DLT.';
            }

            if (DltVariable::fromTag($tag) === null) {
                return "{$match[0]} is not a DLT variable tag. Use {#alphanumeric#}, {#numeric#}, {#url#}, {#urlott#}, {#cbn#} or {#email#}.";
            }
        }

        return null;
    }

    /**
     * The registered text as fixed text and variables in order.
     *
     * @return list<string|DltVariable>
     */
    private function segments(string $registered): array
    {
        $segments = [];
        $offset = 0;
        $registered = $this->normalise($registered);
        preg_match_all(self::VariablePattern, $registered, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            [$whole, $at] = $match[0];
            $tag = $match[1][0] !== '' ? $match[1][0] : ($match[2][0] ?? '');
            $segments[] = substr($registered, $offset, $at - $offset);
            $segments[] = DltVariable::fromTag($tag) ?? DltVariable::Alphanumeric;
            $offset = $at + strlen($whole);
        }

        $segments[] = substr($registered, $offset);

        return array_values(array_filter($segments, fn (string|DltVariable $segment): bool => $segment !== ''));
    }

    private function normalise(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    /**
     * A link is registered when it is one of the entity's links or lies
     * under one of them ("acme.example/offers" covers
     * "https://acme.example/offers/home", not "acme.example.evil.test").
     */
    private function isRegisteredLink(string $value, ?DltEntity $entity): bool
    {
        $link = Str::lower((string) preg_replace('#^https?://#i', '', $value));

        foreach ($entity?->registered_links ?? [] as $registered) {
            $base = rtrim(Str::lower((string) preg_replace('#^https?://#i', '', trim((string) $registered))), '/');

            if ($base !== '' && ($link === $base || Str::startsWith($link, [$base.'/', $base.'?', $base.'#']))) {
                return true;
            }
        }

        return false;
    }

    private function isRegisteredNumber(string $value, ?DltEntity $entity): bool
    {
        $number = $this->digits($value);

        return collect($entity?->registered_numbers ?? [])->contains(fn (mixed $registered): bool => $this->digits((string) $registered) === $number);
    }

    /**
     * A phone number's digits, without India's country code.
     */
    private function digits(string $number): string
    {
        $digits = (string) preg_replace('/\D/', '', $number);

        return strlen($digits) === 12 && str_starts_with($digits, '91') ? substr($digits, 2) : $digits;
    }
}
