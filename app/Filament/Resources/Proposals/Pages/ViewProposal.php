<?php

namespace App\Filament\Resources\Proposals\Pages;

use App\Enums\Feature;
use App\Enums\ProposalStatus;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Filament\Support\DomainRules;
use App\Models\Invoice;
use App\Models\Proposal;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Services\Clients\ProposalManager;
use App\Services\Platform\Entitlements;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * @property Proposal $record
 */
class ViewProposal extends ViewRecord
{
    protected static string $resource = ProposalResource::class;

    public function getTitle(): string
    {
        return 'Proposal: '.$this->record->title;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('send')
                ->label(fn (): string => $this->record->status === ProposalStatus::Draft ? 'Send' : 'Send again')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->visible(fn (): bool => $this->record->status === ProposalStatus::Draft || ($this->record->status === ProposalStatus::Sent && ! $this->record->isExpired()))
                ->modalDescription(fn (): string => $this->record->status === ProposalStatus::Draft
                    ? 'Sending fixes the proposal: it can no longer change. The client gets it by email with a private link to accept or decline it.'
                    : 'Sends the same proposal and link again, for example to another person.')
                ->schema([
                    TextInput::make('email')
                        ->label('Send to')
                        ->email()
                        ->required()
                        ->maxLength(254)
                        ->default(fn (): ?string => $this->defaultRecipient()),
                ])
                ->action(function (array $data): void {
                    DomainRules::attempt(fn (): Proposal => app(ProposalManager::class)->send($this->record, (string) $data['email'], $this->user()));
                    $this->refreshRecord();
                    Notification::make()->title('Proposal sent to '.$data['email'])->success()->send();
                }),
            Action::make('setUp')
                ->label('Set up the client')
                ->icon(Heroicon::OutlinedRocketLaunch)
                ->visible(fn (): bool => ($this->canDraftAgreements() || $this->canDraftInvoices()) && app(ProposalManager::class)->hasSomethingToSetUp($this->record))
                ->modalDescription(fn (): string => $this->record->clientWorkspace() === null
                    ? 'Win the prospect first: agreements and invoices belong to the client.'
                    : 'Creates drafts for you to check: a service agreement for each monthly line and one invoice for the one-time lines.')
                ->schema([
                    Toggle::make('agreements')->label('Draft service agreements for the monthly lines')->default(true)->visible(fn (): bool => $this->canDraftAgreements()),
                    Toggle::make('invoice')->label('Draft an invoice for the one-time lines')->default(true)->visible(fn (): bool => $this->canDraftInvoices()),
                ])
                ->action(function (array $data): void {
                    $result = DomainRules::attempt(fn (): array => app(ProposalManager::class)->setUp(
                        $this->record,
                        $this->user(),
                        $this->canDraftAgreements() && (bool) ($data['agreements'] ?? false),
                        $this->canDraftInvoices() && (bool) ($data['invoice'] ?? false),
                    ));
                    $this->refreshRecord();
                    Notification::make()
                        ->title($result['agreements'].' agreement(s) drafted'.($result['invoice'] !== null ? ' and a draft invoice prepared' : ''))
                        ->success()
                        ->actions($result['invoice'] === null ? [] : [
                            Action::make('openInvoice')->label('Open the invoice')->url(InvoiceResource::getUrl('view', ['record' => $result['invoice']])),
                        ])
                        ->send();
                }),
            ActionGroup::make([
                Action::make('recordAcceptance')
                    ->label('Record acceptance')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->visible(fn (): bool => $this->record->status === ProposalStatus::Sent)
                    ->modalDescription('For a proposal the client accepted another way, such as a signed copy or by email.')
                    ->schema([
                        TextInput::make('name')
                            ->label('Accepted by')
                            ->required()
                            ->maxLength(200)
                            ->default(fn (): ?string => $this->record->prospect?->contact_name),
                    ])
                    ->action(function (array $data): void {
                        DomainRules::attempt(fn (): Proposal => app(ProposalManager::class)->accept($this->record, (string) $data['name'], $this->user()));
                        $this->refreshRecord();
                        Notification::make()->title('Acceptance recorded')->success()->send();
                    }),
                Action::make('recordDecline')
                    ->label('Record decline')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->visible(fn (): bool => $this->record->status === ProposalStatus::Sent)
                    ->schema([
                        Textarea::make('reason')->rows(2)->maxLength(500),
                    ])
                    ->action(function (array $data): void {
                        DomainRules::attempt(fn (): Proposal => app(ProposalManager::class)->decline($this->record, $data['reason'] ?? null, $this->user()));
                        $this->refreshRecord();
                        Notification::make()->title('Decline recorded')->success()->send();
                    }),
                Action::make('link')
                    ->label('Client\'s link')
                    ->icon(Heroicon::OutlinedLink)
                    ->visible(fn (): bool => $this->record->status === ProposalStatus::Sent)
                    ->modalDescription('Anyone with this link can read the proposal and answer it. Share it only with the client.')
                    ->modalContent(fn (): HtmlString => new HtmlString('<p class="break-all select-all rounded-lg bg-gray-50 p-3 font-mono text-sm dark:bg-white/5">'.e(app(ProposalManager::class)->link($this->record)).'</p>'))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('withdraw')
                    ->label('Withdraw')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->visible(fn (): bool => $this->record->status === ProposalStatus::Sent)
                    ->requiresConfirmation()
                    ->modalDescription('The client\'s link will say the proposal was withdrawn and no longer take an answer.')
                    ->action(function (): void {
                        DomainRules::attempt(fn (): Proposal => app(ProposalManager::class)->withdraw($this->record, $this->user()));
                        $this->refreshRecord();
                        Notification::make()->title('Proposal withdrawn')->success()->send();
                    }),
                Action::make('copy')
                    ->label('Copy into a new draft')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->action(function (): void {
                        $copy = DomainRules::attempt(fn (): Proposal => app(ProposalManager::class)->copy($this->record, $this->user()));
                        Notification::make()->title('Draft copy created')->success()->send();
                        $this->redirect(ProposalResource::getUrl('edit', ['record' => $copy]));
                    }),
                Action::make('print')
                    ->label('Print or save as PDF')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->alpineClickHandler('window.print()'),
            ])->label('More')->button()->color('gray'),
            EditAction::make()->visible(fn (): bool => $this->record->isEditable()),
            DeleteAction::make()->label('Delete draft')->visible(fn (): bool => $this->record->isEditable()),
        ];
    }

    private function canDraftAgreements(): bool
    {
        return Gate::allows('create', ServiceAgreement::class) && app(Entitlements::class)->allows(Feature::ServiceDelivery);
    }

    private function canDraftInvoices(): bool
    {
        return Gate::allows('create', Invoice::class) && app(Entitlements::class)->allows(Feature::Finance);
    }

    /**
     * The prospect's contact, else the client's primary contact.
     */
    private function defaultRecipient(): ?string
    {
        return $this->record->prospect?->contact_email
            ?? $this->record->workspace?->contacts()->orderByDesc('is_primary')->orderBy('id')->first()?->email;
    }

    private function refreshRecord(): void
    {
        $this->record->refresh();
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
