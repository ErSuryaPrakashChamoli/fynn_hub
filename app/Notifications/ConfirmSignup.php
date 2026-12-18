<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Answers a signup by email: with the link that makes the account, or, for
 * an address that has an account already, with where to sign in. The page
 * itself never says which, so it cannot be used to find out who has one.
 */
class ConfirmSignup extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $organizationName, public ?string $confirmUrl, public string $loginUrl, public int $hours)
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
        if ($this->confirmUrl === null) {
            return (new MailMessage)
                ->subject('You already have an account on '.config('app.name'))
                ->greeting('Hello,')
                ->line("Someone asked to sign {$this->organizationName} up with this email address, which already has an account.")
                ->action('Sign in', $this->loginUrl)
                ->line('To add another organization, contact us. If this was not you, ignore this email.');
        }

        return (new MailMessage)
            ->subject('Confirm your email to start with '.config('app.name'))
            ->greeting('Hello,')
            ->line("Confirm this email address and choose a password to set up {$this->organizationName}.")
            ->action('Confirm and continue', $this->confirmUrl)
            ->line("This link works for {$this->hours} hours. If this was not you, ignore this email: nothing is set up without it.");
    }
}
