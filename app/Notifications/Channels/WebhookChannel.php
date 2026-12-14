<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;

/**
 * Posts a notification as JSON to a webhook URL (Slack, Microsoft Teams,
 * Google Chat and most chat tools accept a `text` field).
 */
class WebhookChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        $url = $notifiable->routeNotificationFor('fynnhub-webhook', $notification);

        if (! is_string($url) || $url === '' || ! method_exists($notification, 'toWebhook')) {
            return;
        }

        Http::timeout(10)->connectTimeout(5)->post($url, $notification->toWebhook($notifiable))->throw();
    }
}
