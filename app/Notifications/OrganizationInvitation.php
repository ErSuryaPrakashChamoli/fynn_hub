<?php

namespace App\Notifications;

use App\Models\Invitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails an invitation link. The plain token exists only in this message.
 */
class OrganizationInvitation extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public Invitation $invitation, public string $acceptUrl, public string $organizationName, public ?string $inviterName)
    {
        $this->onQueue('monitoring');
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('You are invited to '.$this->organizationName.' on '.config('app.name'))
            ->greeting('Hello,')
            ->line(($this->inviterName ?? 'An administrator').' invited you to join '.$this->organizationName.' as '.$this->invitation->role->getLabel().'.')
            ->action('Accept the invitation', $this->acceptUrl)
            ->line('This link expires on '.$this->invitation->expires_at->toDayDateTimeString().'. If you were not expecting it, ignore this email.');
    }
}
