<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Filament\Support\DomainRules;
use App\Models\Lead;
use App\Models\Organization;
use App\Models\User;
use App\Services\Privacy\PersonalDataRetention;
use App\Services\Reports\CsvExport;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * How long the organization keeps the personal data of its leads, for its
 * owners: the period, what it would erase now, and switching it on. Like
 * privacy requests, it is for members who see every client.
 */
class DataRetention extends Page
{
    protected string $view = 'filament.pages.data-retention';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Data retention';

    protected static ?string $slug = 'data-retention';

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ManageOrganization->value) && TenantContext::workspaceIds() === null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('setPeriod')
                ->label(fn (): string => $this->months() === null ? 'Choose a period' : 'Change the period')
                ->modalDescription('This only shows what the period would erase. Nothing is erased until you switch it on.')
                ->fillForm(fn (): array => ['months' => $this->months()])
                ->schema([
                    TextInput::make('months')
                        ->label('Erase personal data after')
                        ->suffix('months without activity')
                        ->integer()
                        ->minValue(PersonalDataRetention::MinMonths)
                        ->maxValue(PersonalDataRetention::MaxMonths)
                        ->required()
                        ->helperText('How long you may keep it is a legal question: agree the period with your adviser.'),
                ])
                ->action(fn (array $data) => $this->attempt(
                    fn (PersonalDataRetention $retention) => $retention->setPeriod($this->organization(), (int) $data['months'], $this->user()),
                    PersonalDataRetention::months($this->organization()) === (int) $data['months'] ? 'The period stays the same' : 'Check what it would erase, then switch it on',
                )),
            Action::make('download')
                ->label('Download the leads')
                ->color('gray')
                ->visible(fn (): bool => $this->months() !== null)
                ->action(fn (): StreamedResponse => $this->download()),
            Action::make('switchOn')
                ->label('Switch on')
                ->color('danger')
                ->visible(fn (): bool => $this->months() !== null && ! PersonalDataRetention::isOn($this->organization()))
                ->modalHeading('Erase personal data automatically')
                ->modalDescription(fn (): string => $this->consequence())
                ->fillForm(fn (): array => ['months' => $this->months()])
                ->schema([
                    Hidden::make('months'),
                    TextInput::make('confirmation')
                        ->label(fn (): string => 'Type "'.$this->organization()->name.'" to confirm')
                        ->required()
                        ->in(fn (): array => [$this->organization()->name])
                        ->validationMessages(['in' => 'Type the name exactly.']),
                ])
                ->modalSubmitActionLabel('Switch on')
                ->action(fn (array $data) => $this->attempt(
                    fn (PersonalDataRetention $retention) => $retention->switchOn($this->organization(), (int) $data['months'], $this->user()),
                    'Switched on from the coming night',
                )),
            Action::make('switchOff')
                ->label('Switch off')
                ->color('gray')
                ->visible(fn (): bool => $this->months() !== null)
                ->requiresConfirmation()
                ->modalDescription('Personal data is then kept until someone asks for its erasure. What was erased stays erased.')
                ->action(fn () => $this->attempt(fn (PersonalDataRetention $retention) => $retention->setPeriod($this->organization(), null, $this->user()), 'Personal data is kept')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $organization = $this->organization();
        $retention = app(PersonalDataRetention::class);
        $settings = $organization->settings['retention'] ?? [];
        $isOn = PersonalDataRetention::isOn($organization);

        return [
            'months' => $this->months(),
            'isOn' => $isOn,
            'switchedOn' => $isOn ? $this->date(CarbonImmutable::parse($settings['confirmed_at'])) : null,
            'switchedOnBy' => $isOn ? User::query()->find($settings['confirmed_by_user_id'] ?? null)?->name : null,
            'report' => $this->report(),
            'lastRun' => $lastRun = $retention->lastRun(),
            'lastRunOn' => $lastRun === null ? null : $this->date($lastRun->created_at),
        ];
    }

    /**
     * What the period would erase. Counting takes seconds with very many
     * leads, and the page is drawn again with every click, so a count is
     * kept for ten minutes, or until the next run.
     *
     * @return array{cutoff: string, counted_at: string, people: int, leads: int, open_leads: int, import_rows: int, uploads: int, requests: int, years: list<array{year: string, people: int, leads: int}>}|null
     */
    private function report(): ?array
    {
        $organization = $this->organization();
        $retention = app(PersonalDataRetention::class);

        if ($this->months() === null) {
            return null;
        }

        return Cache::remember(
            implode(':', ['data-retention', $organization->getKey(), $this->months(), $retention->lastRun()?->getKey()]),
            now()->addMinutes(10),
            function () use ($organization, $retention): array {
                $report = $retention->report($organization);

                return [...$report, 'cutoff' => $this->date($report['cutoff']), 'counted_at' => CarbonImmutable::now(TenantContext::timezone())->format('H:i')];
            },
        );
    }

    private function consequence(): string
    {
        $report = $this->report();

        return 'The coming night erases the personal data of '.number_format($report['people'] ?? 0).' people on '.number_format($report['leads'] ?? 0)
            .' leads, and from then on every night that of whoever has had no activity for '.$this->months().' months. This cannot be undone.';
    }

    /**
     * The leads whose person is due, without personal data.
     */
    private function download(): StreamedResponse
    {
        abort_unless(self::canAccess(), 403);

        return app(CsvExport::class)->download(
            'data-retention-'.$this->months().'-months.csv',
            ['Lead', 'Client', 'Source', 'Received', 'LMS status', 'LMS record'],
            app(PersonalDataRetention::class)->dueLeads($this->organization())->map(fn (Lead $lead): array => [
                $lead->reference,
                $lead->workspace?->name,
                $lead->source?->name,
                $this->date($lead->received_at),
                $lead->lms_status_label,
                $lead->lms_record_id,
            ]),
        );
    }

    private function attempt(Closure $change, string $done): void
    {
        abort_unless(self::canAccess(), 403);
        DomainRules::attempt(fn () => $change(app(PersonalDataRetention::class)), 'Not changed');
        Notification::make()->title($done)->success()->send();
    }

    private function months(): ?int
    {
        return PersonalDataRetention::months($this->organization());
    }

    private function organization(): Organization
    {
        return TenantContext::organization();
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }

    private function date(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(TenantContext::timezone())->format('d M Y');
    }
}
