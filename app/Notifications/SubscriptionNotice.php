<?php

namespace App\Notifications;

use App\Models\Organization;
use App\Services\Payments\SubscriptionCheckout;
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

    public bool $asksToPay = false;

    public function __construct(public Organization $organization, public string $headline, public string $detail)
    {
        $this->onQueue('monitoring');
    }

    public function askingToPay(bool $asksToPay = true): static
    {
        $this->asksToPay = $asksToPay;

        return $this;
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
        $message = (new MailMessage)
            ->subject($this->headline.': '.$this->organization->name)
            ->greeting('Hello,')
            ->line($this->headline.'.')
            ->line($this->detail);

        // Also for a suspended organization, whose owners cannot open the panel.
        $payUrl = $this->asksToPay ? app(SubscriptionCheckout::class)->payUrl($this->organization) : null;

        return $payUrl === null ? $message : $message->action('Pay online', $payUrl);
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
