<?php

namespace App\Services\Marketing;

use App\Models\MarketingClick;
use App\Models\MarketingMessage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Links in marketing emails. Templates are plain text, so a link is any
 * http(s) address written in it. Each link in a sent message points to
 * FynnHub's redirect, signed for that message and that address only (so it
 * cannot be pointed anywhere else), which records the click and sends the
 * person on. Opens are not tracked: mail apps load images by themselves,
 * so an "open" says little, and a hidden image watches people more than a
 * link they choose to follow.
 */
class LinkTracker
{
    private const string Address = '~https?://[^\s<>"\']+~i';

    /**
     * The text cut into plain text and links, in order. A link's trailing
     * punctuation, and a closing bracket it did not open, stay text.
     *
     * @return list<array{text: string, url: ?string}>
     */
    public static function segments(string $text): array
    {
        preg_match_all(self::Address, $text, $matches, PREG_OFFSET_CAPTURE);

        $segments = [];
        $offset = 0;

        foreach ($matches[0] as [$match, $position]) {
            $url = self::trimmed($match);

            if (! self::isLink($url)) {
                continue;
            }

            if ($position > $offset) {
                $segments[] = ['text' => substr($text, $offset, $position - $offset), 'url' => null];
            }

            $segments[] = ['text' => $url, 'url' => $url];
            $offset = $position + strlen($url);
        }

        if ($offset < strlen($text)) {
            $segments[] = ['text' => substr($text, $offset), 'url' => null];
        }

        return $segments;
    }

    /**
     * Whether an address may be linked to and redirected to.
     */
    public static function isLink(string $url): bool
    {
        return preg_match('~^https?://~i', $url) === 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && filled(parse_url($url, PHP_URL_HOST));
    }

    /**
     * The tracked address of every link in the message's text.
     *
     * @return array<string, string> link => tracked address
     */
    public function links(MarketingMessage $message, string $text): array
    {
        return collect(self::segments($text))
            ->pluck('url')
            ->filter()
            ->unique()
            ->mapWithKeys(fn (string $url): array => [$url => URL::signedRoute('marketing.link', ['message' => $message->getKey(), 'url' => $url])])
            ->all();
    }

    /**
     * Record a click on one of the message's links.
     */
    public function record(MarketingMessage $message, string $url): void
    {
        TenantContext::run($message->organization_id, function () use ($message, $url): void {
            MarketingClick::query()->create([
                'workspace_id' => $message->workspace_id,
                'marketing_message_id' => $message->getKey(),
                'url' => Str::limit($url, 2048, ''),
                'clicked_at' => now(),
            ]);

            MarketingMessage::query()->whereKey($message->getKey())->whereNull('first_clicked_at')->update(['first_clicked_at' => now()]);
        });
    }

    private static function trimmed(string $url): string
    {
        $url = rtrim($url, '.,;:!?');

        foreach ([')' => '(', ']' => '['] as $closing => $opening) {
            while (str_ends_with($url, $closing) && substr_count($url, $closing) > substr_count($url, $opening)) {
                $url = rtrim(substr($url, 0, -1), '.,;:!?');
            }
        }

        return $url;
    }
}
