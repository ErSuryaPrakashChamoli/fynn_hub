<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Filament\Resources\CreditNotes\CreditNoteResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\DomainRules;
use App\Models\CreditNote;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\CreditNotes;
use App\Services\Finance\ExpenseLedger;
use App\Services\Finance\Invoicing;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;

/**
 * @property Invoice $record
 */
class ViewInvoice extends ViewRecord
{
    protected static string $resource = InvoiceResource::class;

    public function getTitle(): string
    {
        return 'Invoice '.$this->record->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('issue')
                ->label('Issue')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->authorize('manage')
                ->visible(fn (): bool => $this->record->status === InvoiceStatus::Draft)
                ->modalDescription(fn (): string => 'Issuing numbers the invoice and fixes it: it can no longer change, only receive payments or be voided. Total: '.$this->money($this->record->total).'.')
                ->schema([
                    TextInput::make('due_in_days')
                        ->label('Due in (days)')
                        ->integer()
                        ->minValue(0)
                        ->maxValue(365)
                        ->required()
                        ->default(fn (): int => BillingProfile::for(TenantContext::organization())->paymentTermsDays),
                ])
                ->action(function (array $data): void {
                    $invoice = DomainRules::attempt(fn (): Invoice => app(Invoicing::class)->issue($this->record, (int) $data['due_in_days'], $this->user()));
                    $this->refreshRecord();
                    Notification::make()->title('Invoice '.$invoice->number.' issued')->success()->send();
                }),
            Action::make('addExpenses')
                ->label('Add billable expenses')
                ->icon(Heroicon::OutlinedReceiptPercent)
                ->color('gray')
                ->authorize('manage')
                ->visible(fn (): bool => $this->record->status === InvoiceStatus::Draft && app(ExpenseLedger::class)->billableFor($this->record)->isNotEmpty())
                ->modalDescription('Each expense is added as a line at what it cost less the tax claimed back, taxed at your default rate. Removing the line frees the expense again.')
                ->schema([
                    CheckboxList::make('expenses')
                        ->hiddenLabel()
                        ->options(fn (): array => app(ExpenseLedger::class)->billableFor($this->record)
                            ->mapWithKeys(fn (Expense $expense): array => [$expense->getKey() => $expense->spent_on->format('d M Y').' · '.$expense->description.' · '.$this->money($expense->rebillMinor() / 100)])
                            ->all())
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $added = DomainRules::attempt(fn (): int => app(ExpenseLedger::class)->addToInvoice($this->record, array_values((array) $data['expenses']), $this->user()));
                    $this->refreshRecord();
                    Notification::make()->title("{$added} expense(s) added")->success()->send();
                }),
            Action::make('addAgreedCharge')
                ->label('Add an agreed charge')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('gray')
                ->authorize('manage')
                ->visible(fn (): bool => $this->record->status === InvoiceStatus::Draft && app(Invoicing::class)->agreedCharges($this->record) !== [])
                ->modalDescription('Adds a line at the price agreed with the client, taxed at your default rate.')
                ->schema([
                    Select::make('charge')
                        ->options(fn (): array => collect(app(Invoicing::class)->agreedCharges($this->record))
                            ->map(fn (array $charge): string => $charge['description'].' · '.$this->money($charge['amount']).' · '.$charge['agreement']->name)
                            ->all())
                        ->required(),
                    TextInput::make('quantity')->numeric()->minValue(0.01)->maxValue(1000)->default(1)->required(),
                ])
                ->action(function (array $data): void {
                    DomainRules::attempt(fn () => app(Invoicing::class)->addAgreedCharge($this->record, (string) $data['charge'], $data['quantity'], $this->user()));
                    $this->refreshRecord();
                    Notification::make()->title('Charge added')->success()->send();
                }),
            Action::make('recordPayment')
                ->label('Record payment')
                ->icon(Heroicon::OutlinedBanknotes)
                ->authorize('manage')
                ->visible(fn (): bool => $this->record->status === InvoiceStatus::Issued)
                ->schema([
                    TextInput::make('amount')->numeric()->required()->minValue(0.01)->step(0.01)->default(fn (): float => $this->record->balance()),
                    DatePicker::make('received_on')->label('Received on')->required()->default(fn (): string => CarbonImmutable::today(TenantContext::timezone())->toDateString()),
                    Select::make('method')->options(PaymentMethod::class)->required()->default(PaymentMethod::BankTransfer->value),
                    TextInput::make('reference')->maxLength(100)->placeholder('UTR, cheque number…'),
                    Textarea::make('notes')->rows(2)->maxLength(500),
                ])
                ->action(function (array $data): void {
                    $method = $data['method'] instanceof PaymentMethod ? $data['method'] : PaymentMethod::from((string) $data['method']);
                    DomainRules::attempt(fn (): InvoicePayment => app(Invoicing::class)->recordPayment(
                        $this->record,
                        $data['amount'],
                        CarbonImmutable::parse(substr((string) $data['received_on'], 0, 10), TenantContext::timezone()),
                        $method,
                        $data['reference'] ?? null,
                        $data['notes'] ?? null,
                        $this->user(),
                    ));
                    $this->refreshRecord();
                    Notification::make()->title($this->record->status === InvoiceStatus::Paid ? 'Payment recorded: the invoice is paid' : 'Payment recorded')->success()->send();
                }),
            Action::make('send')
                ->label('Send to client')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('gray')
                ->authorize('manage')
                ->visible(fn (): bool => in_array($this->record->status, [InvoiceStatus::Issued, InvoiceStatus::Paid], true))
                ->modalDescription(fn (): string => $this->recipientsDescription())
                ->schema([
                    TagsInput::make('addresses')
                        ->label('Also send to')
                        ->placeholder('accounts@client.example')
                        ->nestedRecursiveRules(['email:rfc', 'max:254'])
                        ->rules(['array', 'max:10']),
                ])
                ->action(function (array $data): void {
                    $count = DomainRules::attempt(fn (): int => app(Invoicing::class)->send($this->record, array_values((array) ($data['addresses'] ?? [])), $this->user()));
                    Notification::make()->title("Invoice sent to {$count} recipient(s)")->success()->send();
                }),
            Action::make('creditNote')
                ->label('Issue credit note')
                ->icon(Heroicon::OutlinedReceiptRefund)
                ->color('gray')
                ->authorize('manage')
                ->visible(fn (): bool => in_array($this->record->status, [InvoiceStatus::Issued, InvoiceStatus::Paid], true) && array_sum(app(CreditNotes::class)->creditable($this->record)) > 0)
                ->modalDescription(fn (): string => $this->creditNoteDescription())
                ->schema(fn (): array => [
                    Textarea::make('reason')
                        ->required()
                        ->maxLength(500)
                        ->placeholder('Discount agreed after invoicing, work not delivered, correction of the rate…'),
                    ...$this->record->lines->map(fn (InvoiceLine $line): TextInput => TextInput::make('amounts.'.$line->getKey())
                        ->label($line->description)
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(app(CreditNotes::class)->creditable($this->record)[$line->getKey()] / 100)
                        ->step(0.01)
                        ->helperText('Value before tax to take back, up to '.$this->money(app(CreditNotes::class)->creditable($this->record)[$line->getKey()] / 100).'. Tax at '.rtrim(rtrim((string) $line->tax_rate, '0'), '.').'% is added.'))
                        ->all(),
                ])
                ->action(function (array $data): void {
                    $creditNote = DomainRules::attempt(fn (): CreditNote => app(CreditNotes::class)->issue($this->record, (array) ($data['amounts'] ?? []), (string) $data['reason'], $this->user()));
                    $this->refreshRecord();
                    Notification::make()
                        ->title('Credit note '.$creditNote->number.' issued')
                        ->body($this->record->balanceMinor() < 0 ? 'The client has paid more than they now owe: refund '.$this->money(abs($this->record->balance())).' or set it against a later invoice.' : null)
                        ->success()
                        ->send();
                    $this->redirect(CreditNoteResource::getUrl('view', ['record' => $creditNote]));
                }),
            Action::make('void')
                ->label('Void')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->authorize('manage')
                ->visible(fn (): bool => $this->record->status === InvoiceStatus::Issued && Invoice::toMinor($this->record->amount_paid) === 0 && Invoice::toMinor($this->record->amount_credited) === 0)
                ->modalDescription('The invoice stays on record with its number, marked void. Issue a new invoice if the client still owes money.')
                ->schema([
                    Textarea::make('reason')->required()->maxLength(500),
                ])
                ->action(function (array $data): void {
                    DomainRules::attempt(fn (): Invoice => app(Invoicing::class)->void($this->record, (string) $data['reason'], $this->user()));
                    $this->refreshRecord();
                    Notification::make()->title('Invoice voided')->success()->send();
                }),
            Action::make('print')
                ->label('Print or save as PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->alpineClickHandler('window.print()'),
            EditAction::make()->visible(fn (): bool => $this->record->status === InvoiceStatus::Draft),
            DeleteAction::make()->label('Delete draft')->visible(fn (): bool => $this->record->status === InvoiceStatus::Draft),
        ];
    }

    private function recipientsDescription(): string
    {
        $users = app(Invoicing::class)->clientUsers($this->record);

        return $users->isEmpty()
            ? 'The client has no portal users. Add the addresses to send the invoice to.'
            : 'Sent to the client\'s portal users ('.$users->pluck('name')->implode(', ').') and any addresses you add.';
    }

    private function creditNoteDescription(): string
    {
        $deadline = app(CreditNotes::class)->deadline($this->record);

        return 'Takes back part or all of the invoice, line by line, with its own number. The client then owes less; if they have paid already, the difference is theirs to refund.'
            .($deadline === null ? '' : ' Under GST, credit notes for this invoice must be issued by '.$deadline->format('d M Y').', or before your annual return for that year if you file it earlier.');
    }

    private function money(mixed $amount): string
    {
        return Number::currency((float) $amount, $this->record->currency, 'en_IN');
    }

    private function refreshRecord(): void
    {
        $this->record->refresh();
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
