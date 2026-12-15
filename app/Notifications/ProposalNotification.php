<?php

namespace App\Notifications;

use App\Models\Proposal;
use App\Services\Clients\ProposalDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A proposal emailed to the client: the whole proposal, with the private
 * link to read and answer it online.
 */
class ProposalNotification extends Notification implements ShouldQueue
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
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $document = app(ProposalDocument::class)->data($this->proposal);

        return (new MailMessage)
            ->subject('Proposal: '.$document['title'].' from '.$document['from']['name'])
            ->view(['html' => 'mail.proposal', 'text' => 'mail.proposal-text'], [
                'document' => $document,
                'url' => $this->url,
            ]);
    }
}
