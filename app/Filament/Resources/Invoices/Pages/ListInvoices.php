<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\Months;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Finance\Invoicing;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ListInvoices extends ListRecords
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('prepareRetainers')
                ->label('Prepare retainer invoices')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('create', Invoice::class))
                ->modalDescription('Creates a draft for each active service agreement with a monthly fee that has no invoice for the month yet. Drafts can be checked and changed before issuing.')
                ->schema([
                    Select::make('month')
                        ->options(fn (): array => Months::options(3, 1, TenantContext::timezone()))
                        ->default(fn (): string => now(TenantContext::timezone())->format('Y-m'))
                        ->required(),
                ])
                ->action(function (array $data): void {
                    abort_unless(Gate::allows('create', Invoice::class), 403);
                    $user = Auth::user();
                    $created = app(Invoicing::class)->prepareRetainers(Months::parse($data['month'], TenantContext::timezone()), $user instanceof User ? $user : null);
                    Notification::make()->title($created > 0 ? "{$created} draft invoices prepared" : 'Nothing to prepare: every retainer already has an invoice for the month')->success()->send();
                }),
            CreateAction::make(),
        ];
    }
}
