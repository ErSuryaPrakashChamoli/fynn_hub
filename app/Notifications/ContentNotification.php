<?php

namespace App\Notifications;

use App\Models\ContentItem;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a member about a content item: ready for their review, approved,
 * or sent back with changes. Shown in the panel and emailed.
 */
class ContentNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public ContentItem $contentItem,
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
            ->subject($this->headline.': '.$this->contentItem->title)
            ->line($this->headline.' — "'.$this->contentItem->title.'".');

        if (filled($this->detail)) {
            $message->line($this->detail);
        }

        return $message->action('Open the content', $this->url);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title($this->headline)
            ->body($this->contentItem->title)
            ->icon('heroicon-o-photo')
            ->actions([
                Action::make('open')->label('Open')->url($this->url)->markAsRead(),
            ])
            ->getDatabaseMessage();
    }
}
