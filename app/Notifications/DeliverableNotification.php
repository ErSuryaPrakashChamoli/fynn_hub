<?php

namespace App\Notifications;

use App\Models\Deliverable;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a member about a deliverable: assigned to them, ready for the
 * client's approval, approved, or sent back for changes. Shown in the
 * panel and emailed.
 */
class DeliverableNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public Deliverable $deliverable,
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
            ->subject($this->headline.': '.$this->deliverable->title)
            ->line($this->headline.' — "'.$this->deliverable->title.'".');

        if (filled($this->detail)) {
            $message->line($this->detail);
        }

        return $message->action('Open the deliverable', $this->url);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title($this->headline)
            ->body($this->deliverable->title)
            ->icon('heroicon-o-clipboard-document-check')
            ->actions([
                Action::make('open')->label('Open')->url($this->url)->markAsRead(),
            ])
            ->getDatabaseMessage();
    }
}
