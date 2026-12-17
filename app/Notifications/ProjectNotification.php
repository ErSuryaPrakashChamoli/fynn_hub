<?php

namespace App\Notifications;

use App\Models\Project;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a member about a project: a task assigned to them or a milestone
 * reached. Shown in the panel and emailed.
 */
class ProjectNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public Project $project,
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
            ->subject($this->headline.': '.$this->project->name)
            ->line($this->headline.' in the project "'.$this->project->name.'".');

        if (filled($this->detail)) {
            $message->line($this->detail);
        }

        return $message->action('Open the project', $this->url);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title($this->headline)
            ->body($this->project->name.(filled($this->detail) ? ': '.$this->detail : ''))
            ->icon('heroicon-o-briefcase')
            ->actions([
                Action::make('open')->label('Open')->url($this->url)->markAsRead(),
            ])
            ->getDatabaseMessage();
    }
}
