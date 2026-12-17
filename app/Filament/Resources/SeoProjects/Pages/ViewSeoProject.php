<?php

namespace App\Filament\Resources\SeoProjects\Pages;

use App\Enums\PageSpeedStrategy;
use App\Enums\SeoSpeedCheckStatus;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Resources\SeoAudits\SeoAuditResource;
use App\Filament\Resources\SeoProjects\SeoProjectResource;
use App\Filament\Support\DomainRules;
use App\Models\SeoCompetitor;
use App\Models\SeoProject;
use App\Models\SeoSpeedCheck;
use App\Models\User;
use App\Services\Seo\SeoProjects;
use App\Services\Seo\SeoRankingImporter;
use App\Services\Seo\SeoRankingReport;
use App\Services\Seo\SeoSpeedChecks;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * @property SeoProject $record
 */
class ViewSeoProject extends ViewRecord
{
    protected static string $resource = SeoProjectResource::class;

    /**
     * @var Collection<int, array<string, mixed>>|null
     */
    private ?Collection $keywordReport = null;

    /**
     * The latest completed check on each device, and the latest check of
     * any status when a newer one is waiting or failed.
     *
     * @return list<array{strategy: string, completed: ?SeoSpeedCheck, latest: ?SeoSpeedCheck}>
     */
    public function speedChecks(): array
    {
        return array_map(fn (PageSpeedStrategy $strategy): array => [
            'strategy' => $strategy->getLabel(),
            'completed' => $this->record->latestSpeedCheck($strategy, SeoSpeedCheckStatus::Completed),
            'latest' => $this->record->latestSpeedCheck($strategy),
        ], PageSpeedStrategy::cases());
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function keywordGroups(): Collection
    {
        return app(SeoRankingReport::class)->groups($this->keywordReport());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function competition(): array
    {
        return app(SeoRankingReport::class)->competition($this->record, $this->keywordReport());
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->auditAction(),
            $this->speedAction(),
            $this->importRankingsAction(),
            EditAction::make(),
        ];
    }

    protected function speedAction(): Action
    {
        return Action::make('checkSpeed')
            ->label('Check speed')
            ->icon(Heroicon::OutlinedBolt)
            ->authorize('update')
            ->visible(fn (): bool => $this->record->is_active)
            ->requiresConfirmation()
            ->modalDescription(fn (): string => "Google PageSpeed Insights loads {$this->record->start_url} as a phone and as a computer. It runs in the background and takes a minute or two."
                .(filled(config('fynnhub.seo.pagespeed_key')) ? '' : ' No PageSpeed API key is set, so Google may refuse the check.'))
            ->action(function (): void {
                DomainRules::attempt(fn (): array => app(SeoSpeedChecks::class)->request($this->record, $this->user()));

                Notification::make()->title('Speed check started')->success()->send();
            });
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
            ->modalDescription('A rank tracker or Search Console export: a keyword (or query) and a position column; date, URL, location, device, search volume and group when present. New keywords are added.')
            ->schema([
                Select::make('competitor_id')
                    ->label('Positions of')
                    ->options(fn (): array => $this->record->competitors()->orderBy('domain')->get()->mapWithKeys(fn (SeoCompetitor $competitor): array => [$competitor->getKey() => $competitor->label()])->all())
                    ->placeholder(fn (): string => "{$this->record->domain} (this site)")
                    ->helperText('Choose a competitor when the export tracks its domain.')
                    ->visible(fn (): bool => $this->record->competitors()->exists()),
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
                        filled($data['competitor_id'] ?? null) ? $this->record->competitors()->findOrFail((int) $data['competitor_id']) : null,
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

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function keywordReport(): Collection
    {
        return $this->keywordReport ??= app(SeoRankingReport::class)->keywords($this->record);
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
