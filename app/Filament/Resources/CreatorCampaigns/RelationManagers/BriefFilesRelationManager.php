<?php

namespace App\Filament\Resources\CreatorCampaigns\RelationManagers;

use App\Enums\CreatorFileKind;
use App\Filament\Support\CreatorFileUploads;
use App\Filament\Support\DomainRules;
use App\Models\CreatorCampaign;
use App\Models\CreatorFile;
use App\Models\User;
use App\Services\Creators\CreatorBriefs;
use App\Services\Creators\CreatorFiles;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;

/**
 * Files attached to the campaign's brief: references, guidelines, product
 * sheets. Each is held back until its malware scan passes, and changing
 * them makes a new version of the brief to approve.
 */
class BriefFilesRelationManager extends RelationManager
{
    protected static string $relationship = 'briefFiles';

    protected static ?string $title = 'Brief files';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('file_name')->label('File')->wrap(),
                TextColumn::make('size')->formatStateUsing(fn (int $state): string => Number::fileSize($state)),
                TextColumn::make('scan_status')->label('Malware scan')->badge()->tooltip(fn (CreatorFile $record): ?string => $record->scan_detail),
                TextColumn::make('created_at')->label('Added')->dateTime('d M Y, H:i', timezone: fn (): string => TenantContext::timezone()),
            ])
            ->headerActions([
                Action::make('attach')
                    ->label('Attach file')
                    ->icon(Heroicon::OutlinedPaperClip)
                    ->visible(fn (): bool => $this->campaign()->status->isOpen() && Gate::allows('update', $this->campaign()))
                    ->schema([
                        CreatorFileUploads::field('file', CreatorFileKind::Brief, CreatorFiles::BriefTypes)->label('File')->required(),
                    ])
                    ->modalDescription('A written brief becomes a new version that needs approval again.')
                    ->action(function (array $data): void {
                        $file = DomainRules::attempt(fn (): CreatorFile => app(CreatorBriefs::class)->attach($this->campaign(), (string) $data['file'], (string) ($data['file_name'] ?? basename((string) $data['file'])), $this->user()));
                        Notification::make()->title("\"{$file->file_name}\" attached")->body('It can be approved once its malware check passes.')->success()->send();
                    }),
            ])
            ->recordActions([
                CreatorFileUploads::downloadAction('download', 'Download', fn (CreatorFile $record): CreatorFile => $record),
                Action::make('remove')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->visible(fn (CreatorFile $record): bool => $this->campaign()->status->isOpen() && Gate::allows('delete', $record))
                    ->requiresConfirmation()
                    ->modalDescription('The file is deleted, and a written brief becomes a new version that needs approval again.')
                    ->action(function (CreatorFile $record): void {
                        DomainRules::attempt(fn () => app(CreatorBriefs::class)->detach($record, $this->user()));
                        Notification::make()->title("\"{$record->file_name}\" removed")->success()->send();
                    }),
            ])
            ->emptyStateHeading('No files')
            ->emptyStateDescription('Attach the brand guidelines, product sheet or references the creators need.');
    }

    private function campaign(): CreatorCampaign
    {
        $campaign = $this->getOwnerRecord();
        assert($campaign instanceof CreatorCampaign);

        return $campaign;
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
