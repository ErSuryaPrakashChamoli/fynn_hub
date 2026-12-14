<?php

namespace App\Notifications;

use App\Models\ClientRequest;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a member about activity on a client request: raised, answered,
 * status changed or escalated. Shown in the panel's notification tray and
 * emailed. Internal notes never produce a notification to a client user.
 */
class ClientRequestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public ClientRequest $clientRequest,
        public string $headline,
        public ?string $detail,
        public string $url,
    ) {
        $this->onQueue('monitoring');
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject($this->clientRequest->reference().': '.$this->headline)
            ->line($this->headline.' — "'.$this->clientRequest->subject.'".');

        if (filled($this->detail)) {
            $message->line($this->detail);
        }

        return $message->action('Open the request', $this->url);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title($this->clientRequest->reference().': '.$this->headline)
            ->body($this->clientRequest->subject)
            ->icon('heroicon-o-lifebuoy')
            ->actions([
                Action::make('open')->label('Open')->url($this->url)->markAsRead(),
            ])
            ->getDatabaseMessage();
    }
}
