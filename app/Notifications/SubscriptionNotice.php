<?php

namespace App\Notifications;

use App\Models\Organization;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an organization's owners that their trial or subscription is about
 * to end, is unpaid or has ended. Shown in the panel and emailed.
 */
class SubscriptionNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public Organization $organization, public string $headline, public string $detail)
    {
        $this->onQueue('monitoring');
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->headline.': '.$this->organization->name)
            ->greeting('Hello,')
            ->line($this->headline.'.')
            ->line($this->detail);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title($this->headline)
            ->body($this->organization->name.': '.$this->detail)
            ->icon('heroicon-o-credit-card')
            ->getDatabaseMessage();
    }
}
