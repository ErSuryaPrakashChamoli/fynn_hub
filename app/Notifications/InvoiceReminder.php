<?php

namespace App\Notifications;

use App\Models\Invoice;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;

/**
 * Reminds the client that an invoice is past due: what is still owed, since
 * when, and how to pay. Portal users also get it in the panel, with a link
 * to the invoice.
 */
class InvoiceReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public Invoice $invoice,
        public string $sellerName,
        public ?string $paymentInstructions,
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
        $message = (new MailMessage)
            ->subject("Reminder: invoice {$this->invoice->number} from {$this->sellerName} is overdue")
            ->greeting('Hello,')
            ->line("Invoice {$this->invoice->number} of {$this->invoice->issue_date?->format('d M Y')} was due on {$this->invoice->due_date?->format('d M Y')}. {$this->balance()} is still unpaid.")
            ->line('If you have already paid, thank you, and please ignore this reminder.');

        if (filled($this->paymentInstructions)) {
            $message->line('How to pay: '.$this->paymentInstructions);
        }

        if ($notifiable instanceof User && $this->url !== null) {
            $message->action('View the invoice', $this->url);
        }

        return $message->salutation('Regards, '.$this->sellerName);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title("Invoice {$this->invoice->number} is overdue")
            ->body($this->balance().' unpaid, due '.$this->invoice->due_date?->format('d M Y'))
            ->icon('heroicon-o-clock')
            ->warning()
            ->actions($this->url === null ? [] : [
                Action::make('open')->label('Open')->url($this->url)->markAsRead(),
            ])
            ->getDatabaseMessage();
    }

    private function balance(): string
    {
        return Number::currency($this->invoice->balance(), $this->invoice->currency, 'en_IN');
    }
}
