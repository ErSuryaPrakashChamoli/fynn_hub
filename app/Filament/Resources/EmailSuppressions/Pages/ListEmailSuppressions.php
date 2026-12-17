<?php

namespace App\Filament\Resources\EmailSuppressions\Pages;

use App\Filament\Resources\EmailSuppressions\EmailSuppressionResource;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Support\DomainRules;
use App\Services\Marketing\EmailSuppressions;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;

class ListEmailSuppressions extends ListRecords
{
    protected static string $resource = EmailSuppressionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->importAction(),
            $this->suppressAction(),
        ];
    }

    protected function suppressAction(): Action
    {
        return Action::make('suppress')
            ->label('Stop emailing an address')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->authorize('create')
            ->modalDescription('No campaign or enquiry email goes to the address until a member allows it again.')
            ->schema([
                TextInput::make('email')->label('Email address')->email()->required()->maxLength(191),
                Textarea::make('note')->label('Why')->maxLength(500)->rows(3)
                    ->placeholder('For example: asked by phone not to be emailed; the address belongs to someone else.'),
            ])
            ->action(function (array $data): void {
                DomainRules::attempt(fn () => app(EmailSuppressions::class)->suppress((string) $data['email'], $data['note'] ?? null, EmailSuppressionResource::user()));
                Notification::make()->title('The address will not be emailed')->success()->send();
            });
    }

    protected function importAction(): Action
    {
        return Action::make('import')
            ->label('Import bounces and complaints')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('gray')
            ->authorize('create')
            ->modalDescription('The bounce and spam complaint export from your mail provider: an address column ("Email" or "Recipient") and a kind column ("Type" or "Event": hard or soft bounce, complaint or spam), with the date and reason when present. Hard bounces and complaints are suppressed at once; soft bounces once an address has '.config('fynnhub.marketing.soft_bounce_limit').' within '.config('fynnhub.marketing.soft_bounce_window_days').' days. Reports already read are skipped.')
            ->schema([
                FileUpload::make('file')
                    ->label('Bounce and complaint file')
                    ->disk(fn (): string => (string) config('fynnhub.imports.disk'))
                    ->directory(fn (): string => 'email-feedback/'.TenantContext::id())
                    ->visibility('private')
                    ->acceptedFileTypes(LeadImportResource::AcceptedFileTypes)
                    ->maxSize(fn (): int => (int) config('fynnhub.imports.max_file_kilobytes'))
                    ->storeFileNamesIn('file_name')
                    ->preventFilePathTampering()
                    ->required(),
            ])
            ->action(function (array $data): void {
                $disk = Storage::disk((string) config('fynnhub.imports.disk'));

                try {
                    $result = DomainRules::attempt(fn (): array => app(EmailSuppressions::class)->import(
                        $disk->path((string) $data['file']),
                        (string) ($data['file_name'] ?? $data['file']),
                        EmailSuppressionResource::user(),
                    ));
                } finally {
                    $disk->delete((string) $data['file']);
                }

                $notification = Notification::make()
                    ->title("{$result['recorded']} reports read, {$result['suppressed']} addresses suppressed")
                    ->body(collect([
                        $result['already_kept'] > 0 ? "{$result['already_kept']} were already read before." : null,
                        $result['failed'] > 0 ? "{$result['failed']} rows not read: ".collect($result['errors'])->take(3)->map(fn (array $error): string => "row {$error['row']}: {$error['message']}")->implode('; ') : null,
                    ])->filter()->implode(' '));

                ($result['failed'] > 0 ? $notification->warning() : $notification->success())->send();
            });
    }
}
