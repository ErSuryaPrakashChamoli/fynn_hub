<?php

namespace App\Notifications;

use App\Models\Alert;
use App\Notifications\Channels\WebhookChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the operations team about a FynnHub alert. Contains no customer
 * personal data.
 */
class AlertRaised extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300];

    public function __construct(public Alert $alert)
    {
        $this->onQueue('monitoring');
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $channels = [];

        if ($notifiable instanceof AnonymousNotifiable) {
            if (filled($notifiable->routeNotificationFor('mail', $this))) {
                $channels[] = 'mail';
            }

            if (filled($notifiable->routeNotificationFor('fynnhub-webhook', $this))) {
                $channels[] = WebhookChannel::class;
            }
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('[FynnHub '.$this->alert->severity->getLabel().'] '.$this->alert->title)
            ->line($this->alert->message ?? $this->alert->title)
            ->line('Seen '.$this->alert->occurrences.' time(s), first at '.$this->alert->first_seen_at->toDayDateTimeString().'.')
            ->action('Open FynnHub alerts', url('/admin/alerts'));
    }

    /**
     * @return array{text: string}
     */
    public function toWebhook(object $notifiable): array
    {
        return [
            'text' => sprintf(
                '[FynnHub %s] %s%s (seen %d time(s)) %s',
                strtoupper($this->alert->severity->value),
                $this->alert->title,
                $this->alert->message === null ? '' : ': '.$this->alert->message,
                $this->alert->occurrences,
                url('/admin/alerts'),
            ),
        ];
    }
}
