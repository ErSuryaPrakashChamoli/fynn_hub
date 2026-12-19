<?php

namespace App\Filament\Resources\SeoProjects\Pages;

use App\Enums\AnalysisKind;
use App\Enums\PageSpeedStrategy;
use App\Enums\Permission;
use App\Enums\SearchConsoleDimension;
use App\Enums\SeoSpeedCheckStatus;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Resources\SeoAudits\SeoAuditResource;
use App\Filament\Resources\SeoProjects\SeoProjectResource;
use App\Filament\Support\AnalysisAction;
use App\Filament\Support\DomainRules;
use App\Jobs\ImportGoogleFigures;
use App\Models\GoogleConnection;
use App\Models\SeoCompetitor;
use App\Models\SeoProject;
use App\Models\SeoSpeedCheck;
use App\Models\User;
use App\Services\Analysis\AnalysisFigures;
use App\Services\Analysis\AnalysisSources;
use App\Services\Google\SearchConsoleImport;
use App\Services\Seo\RankChecks;
use App\Services\Seo\SearchConsoleReport;
use App\Services\Seo\SeoProjects;
use App\Services\Seo\SeoRankingImporter;
use App\Services\Seo\SeoRankingReport;
use App\Services\Seo\SeoSpeedChecks;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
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
     * The Search Console properties listed in this request, by Google account.
     *
     * @var array<int, array{sites: array<string, string>, error: ?string}>
     */
    private array $searchConsoleSites = [];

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

    /**
     * The Search Console figures of the 28 days up to the latest imported.
     *
     * @return array{connected: bool, site: ?string, imported_at: ?CarbonImmutable, last_error: ?string, period: ?string, totals: ?array<string, mixed>, queries: Collection<int, array<string, mixed>>, pages: Collection<int, array<string, mixed>>}
     */
    public function searchConsole(): array
    {
        $report = app(SearchConsoleReport::class);
        $period = $report->latestPeriod($this->record);

        return [
            'connected' => $this->record->importsSearchConsole(),
            'site' => $this->record->search_console_site,
            'imported_at' => $this->record->search_console_imported_at === null ? null : CarbonImmutable::instance($this->record->search_console_imported_at)->setTimezone(TenantContext::timezone()),
            'last_error' => $this->record->search_console_last_error,
            'period' => $period === null ? null : $period[0]->format('d M Y').' – '.$period[1]->format('d M Y'),
            'totals' => $period === null ? null : $report->totals($this->record, ...$period),
            'queries' => $period === null ? collect() : $report->top($this->record, SearchConsoleDimension::Query, ...$period),
            'pages' => $period === null ? collect() : $report->top($this->record, SearchConsoleDimension::Page, ...$period),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->auditAction(),
            $this->speedAction(),
            $this->importRankingsAction(),
            AnalysisAction::make(
                AnalysisKind::Seo,
                fn (): AnalysisFigures => app(AnalysisSources::class)->seo($this->record),
                'the client\'s name and this project\'s figures: the latest audit and speed checks, its keywords, its competitors, and the searches and pages from Search Console',
            )->label('Suggest improvements'),
            ActionGroup::make([
                $this->searchConsoleAction(),
                $this->importSearchConsoleAction(),
                $this->disconnectSearchConsoleAction(),
            ])
                ->label('Search Console')
                ->icon(Heroicon::OutlinedMagnifyingGlass)
                ->color('gray')
                ->button(),
            ActionGroup::make([
                $this->rankChecksAction(),
                $this->stopRankChecksAction(),
            ])
                ->label('Daily positions')
                ->icon(Heroicon::OutlinedChartBar)
                ->color('gray')
                ->button(),
            EditAction::make(),
        ];
    }

    /**
     * Choosing the Google account and property is for members who manage
     * integrations: the account may see other clients' properties, which a
     * member limited to some clients must not import or list.
     */
    protected function searchConsoleAction(): Action
    {
        return Action::make('searchConsole')
            ->label(fn (): string => $this->record->importsSearchConsole() ? 'Change property' : 'Connect Search Console')
            ->icon(Heroicon::OutlinedLink)
            ->authorize(fn (): bool => Gate::allows('update', $this->record) && Gate::allows(Permission::ManageIntegrations->value))
            ->modalHeading('Search Console')
            ->modalDescription('FLI reads the property\'s Google Search clicks, impressions and average position every night, with each day\'s most clicked queries and pages. The last 30 days are read at once.')
            ->fillForm(fn (): array => [
                'google_connection_id' => $this->record->google_connection_id,
                'search_console_site' => $this->record->search_console_site,
            ])
            ->schema([
                Select::make('google_connection_id')
                    ->label('Google account')
                    ->options(fn (): array => GoogleConnection::optionsFor(GoogleConnection::SearchConsoleScope))
                    ->helperText('Connected under Integrations → Google accounts; it needs to be a user of the Search Console property.')
                    ->required()
                    ->live(),
                TextInput::make('search_console_site')
                    ->label('Search Console property')
                    ->placeholder('sc-domain:'.$this->record->domain)
                    ->required()
                    ->maxLength(300)
                    ->datalist(fn (Get $get): array => array_keys($this->searchConsoleSites($get)['sites']))
                    ->helperText(fn (Get $get): string => $this->searchConsoleSitesHelp($get)),
            ])
            ->action(function (array $data): void {
                DomainRules::attempt(fn (): SeoProject => app(SearchConsoleImport::class)->connect(
                    $this->record,
                    filled($data['google_connection_id'] ?? null) ? (int) $data['google_connection_id'] : null,
                    $data['search_console_site'] ?? null,
                ));

                Notification::make()->title('Search Console connected')->body('The last 30 days are being imported; then every night.')->success()->send();
            });
    }

    protected function importSearchConsoleAction(): Action
    {
        return Action::make('importSearchConsole')
            ->label('Import now')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->authorize('update')
            ->visible(fn (): bool => $this->record->importsSearchConsole())
            ->requiresConfirmation()
            ->modalDescription('The last 30 days are read again from Search Console and replace what FLI holds for them.')
            ->action(function (): void {
                ImportGoogleFigures::dispatch(ImportGoogleFigures::SearchConsole, $this->record->getKey(), 30);

                Notification::make()->title('Importing Search Console')->body('The figures are updated in a few minutes.')->success()->send();
            });
    }

    protected function disconnectSearchConsoleAction(): Action
    {
        return Action::make('disconnectSearchConsole')
            ->label('Stop importing')
            ->icon(Heroicon::OutlinedXCircle)
            ->authorize('update')
            ->visible(fn (): bool => $this->record->importsSearchConsole())
            ->requiresConfirmation()
            ->modalDescription('FLI stops reading the property. Figures already imported stay.')
            ->action(function (): void {
                app(SearchConsoleImport::class)->disconnect($this->record);

                Notification::make()->title('Search Console is no longer imported')->success()->send();
            });
    }

    /**
     * Each check is charged to FLI's account at the rank-check provider,
     * so the description says how many keywords a day may be checked.
     */
    protected function rankChecksAction(): Action
    {
        return Action::make('checkRankings')
            ->label(fn (): string => $this->record->checksRankings() ? 'Change where positions are checked' : 'Check positions daily')
            ->icon(Heroicon::OutlinedMapPin)
            ->authorize('update')
            ->visible(fn (): bool => $this->record->is_active && app(RankChecks::class)->isAvailable())
            ->modalHeading('Daily position checks')
            ->modalDescription(fn (): string => "FLI looks each active keyword up on Google once a day, as a searcher in the place given would, and keeps the position of {$this->record->domain} and of its competitors. The rank-check provider charges each check; the organization's keywords are checked up to ".config('fynnhub.seo.rank_daily_keywords').' a day.')
            ->fillForm(fn (): array => ['rank_location' => $this->record->rank_location, 'rank_language' => $this->record->rank_language ?? 'en'])
            ->schema([
                TextInput::make('rank_location')
                    ->label('Place')
                    ->placeholder('India')
                    ->required()
                    ->maxLength(150)
                    ->helperText('As the provider names places, such as India or Mumbai,Maharashtra,India. A keyword with its own location is checked there instead.'),
                TextInput::make('rank_language')
                    ->label('Language')
                    ->placeholder('en')
                    ->required()
                    ->maxLength(10)
                    ->helperText('The language code of the searches, such as en or hi.'),
            ])
            ->action(function (array $data): void {
                DomainRules::attempt(fn (): SeoProject => app(RankChecks::class)->enable($this->record, $data['rank_location'] ?? null, $data['rank_language'] ?? null, $this->user()));

                Notification::make()->title('Positions are checked daily')->body('The first positions appear within a few hours.')->success()->send();
            });
    }

    protected function stopRankChecksAction(): Action
    {
        return Action::make('stopRankChecks')
            ->label('Stop daily checks')
            ->icon(Heroicon::OutlinedXCircle)
            ->authorize('update')
            ->visible(fn (): bool => $this->record->checksRankings())
            ->requiresConfirmation()
            ->modalDescription('FLI stops checking this project\'s keywords. Positions already checked stay.')
            ->action(function (): void {
                app(RankChecks::class)->disable($this->record, $this->user());

                Notification::make()->title('Positions are no longer checked daily')->success()->send();
            });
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

    /**
     * The properties the chosen account can use, or why they could not be
     * listed.
     *
     * @return array{sites: array<string, string>, error: ?string}
     */
    private function searchConsoleSites(Get $get): array
    {
        $connectionId = (int) $get('google_connection_id');

        return $this->searchConsoleSites[$connectionId] ??= (function () use ($connectionId): array {
            $connection = $connectionId === 0 ? null : GoogleConnection::query()->find($connectionId);

            return $connection instanceof GoogleConnection && $connection->isUsable(GoogleConnection::SearchConsoleScope)
                ? app(SearchConsoleImport::class)->cachedSites($connection)
                : ['sites' => [], 'error' => null];
        })();
    }

    private function searchConsoleSitesHelp(Get $get): string
    {
        $found = $this->searchConsoleSites($get);

        return match (true) {
            $found['error'] !== null => $found['error'],
            $found['sites'] !== [] => 'The account can use: '.implode(', ', array_slice($found['sites'], 0, 8)).(count($found['sites']) > 8 ? ' and '.(count($found['sites']) - 8).' more.' : '.'),
            filled($get('google_connection_id')) => 'The account is not a user of any Search Console property yet: add it in Search Console → Settings → Users and permissions.',
            default => 'sc-domain:example.com for a domain property, or the address with https:// and a closing slash for a URL-prefix property.',
        };
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
