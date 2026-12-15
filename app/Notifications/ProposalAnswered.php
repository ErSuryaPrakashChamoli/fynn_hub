<?php

namespace App\Notifications;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the member who sent a proposal that the client answered it
 * through its link. Shown in the panel's notification tray and emailed.
 */
class ProposalAnswered extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public Proposal $proposal,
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
            ->subject($this->headline())
            ->line($this->detail());

        if (filled($this->proposal->response_note)) {
            $message->line('Their reason: "'.$this->proposal->response_note.'"');
        }

        return $message->action('Open the proposal', $this->url);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title($this->headline())
            ->body($this->detail())
            ->icon($this->proposal->status === ProposalStatus::Accepted ? 'heroicon-o-check-badge' : 'heroicon-o-x-circle')
            ->actions([
                Action::make('open')->label('Open')->url($this->url)->markAsRead(),
            ])
            ->getDatabaseMessage();
    }

    private function headline(): string
    {
        return 'Proposal '.($this->proposal->status === ProposalStatus::Accepted ? 'accepted' : 'declined').': '.$this->proposal->title;
    }

    private function detail(): string
    {
        return $this->proposal->status === ProposalStatus::Accepted
            ? $this->proposal->clientName().' accepted the proposal (accepted by '.$this->proposal->accepted_by_name.').'
            : $this->proposal->clientName().' declined the proposal.';
    }
}
