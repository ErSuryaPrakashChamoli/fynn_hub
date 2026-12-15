<?php

namespace App\Notifications;

use App\Models\Invoice;
use App\Models\User;
use App\Services\Finance\InvoiceDocument;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;

/**
 * An invoice sent to the client: the whole invoice in the email, with a
 * link to it in the portal for the client's portal users.
 */
class InvoiceNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public Invoice $invoice,
        public ?string $url,
    ) {
        $this->onQueue('monitoring');
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User ? ['database', 'mail'] : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $document = app(InvoiceDocument::class)->data($this->invoice);

        return (new MailMessage)
            ->subject($document['title'].' '.$document['number'].' from '.($document['seller']['name'] ?? 'us'))
            ->view(['html' => 'mail.invoice', 'text' => 'mail.invoice-text'], [
                'document' => $document,
                'url' => $notifiable instanceof User ? $this->url : null,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title('New invoice '.$this->invoice->number)
            ->body(Number::currency((float) $this->invoice->total, $this->invoice->currency, 'en_IN').($this->invoice->due_date === null ? '' : ', due '.$this->invoice->due_date->format('d M Y')))
            ->icon('heroicon-o-document-currency-rupee')
            ->actions($this->url === null ? [] : [
                Action::make('open')->label('Open')->url($this->url)->markAsRead(),
            ])
            ->getDatabaseMessage();
    }
}
