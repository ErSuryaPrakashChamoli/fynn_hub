<?php

namespace App\Filament\Resources\SeoProjects\Pages;

use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Resources\SeoAudits\SeoAuditResource;
use App\Filament\Resources\SeoProjects\SeoProjectResource;
use App\Filament\Support\DomainRules;
use App\Models\SeoProject;
use App\Models\User;
use App\Services\Seo\SeoProjects;
use App\Services\Seo\SeoRankingImporter;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;

/**
 * @property SeoProject $record
 */
class ViewSeoProject extends ViewRecord
{
    protected static string $resource = SeoProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->auditAction(),
            $this->importRankingsAction(),
            EditAction::make(),
        ];
    }

    protected function auditAction(): Action
    {
        return Action::make('runAudit')
            ->label('Run site audit')
            ->icon(Heroicon::OutlinedBugAnt)
            ->authorize('update')
            ->visible(fn (): bool => $this->record->is_active)
            ->requiresConfirmation()
            ->modalDescription(fn (): string => 'Checks up to '.config('fynnhub.seo.audit_max_pages')." pages of {$this->record->domain}, as a search engine would. It runs in the background.")
            ->action(function (): void {
                $audit = DomainRules::attempt(fn () => app(SeoProjects::class)->requestAudit($this->record, $this->user()));

                Notification::make()->title('Audit started')->success()->send();
                $this->redirect(SeoAuditResource::getUrl('view', ['record' => $audit]));
            });
    }

    protected function importRankingsAction(): Action
    {
        return Action::make('importRankings')
            ->label('Import rankings')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->authorize('update')
            ->modalDescription('A rank tracker or Search Console export: a keyword (or query) and a position column; date, URL, location, device and search volume when present. New keywords are added.')
            ->schema([
                FileUpload::make('file')
                    ->label('Rankings file')
                    ->disk(fn (): string => (string) config('fynnhub.imports.disk'))
                    ->directory(fn (): string => 'seo-rankings/'.TenantContext::id())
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
                    $result = DomainRules::attempt(fn (): array => app(SeoRankingImporter::class)->import(
                        $this->record,
                        $disk->path((string) $data['file']),
                        (string) ($data['file_name'] ?? $data['file']),
                        $this->user(),
                    ));
                } finally {
                    $disk->delete((string) $data['file']);
                }

                $notification = Notification::make()
                    ->title("{$result['imported']} positions imported")
                    ->body(collect([
                        $result['keywords_added'] > 0 ? "{$result['keywords_added']} new keywords tracked." : null,
                        $result['failed'] > 0 ? "{$result['failed']} rows not imported: ".collect($result['errors'])->take(3)->map(fn (array $error): string => "row {$error['row']}: {$error['message']}")->implode('; ') : null,
                    ])->filter()->implode(' '));

                ($result['failed'] > 0 ? $notification->warning() : $notification->success())->send();
            });
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
