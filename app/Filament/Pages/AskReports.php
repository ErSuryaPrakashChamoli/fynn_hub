<?php

namespace App\Filament\Pages;

use App\Enums\LeadChannel;
use App\Enums\ReportDimension;
use App\Enums\ReportMetric;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\CustomReports\CustomReportResource;
use App\Models\CustomReport;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Reports\CustomReportBuilder;
use App\Services\Reports\ReportQuestions;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * Ask a question about leads in plain words. The AI chooses a custom
 * report's settings; they are shown for the member to check, with the
 * figures FLI works out for them. A report worth having again is saved
 * like any other custom report.
 *
 * @property-read Schema $form
 */
class AskReports extends Page
{
    protected string $view = 'filament.pages.ask-reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 96;

    protected static ?string $title = 'Ask a question';

    protected static ?string $slug = 'ask';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * The question answered below, and the report settings chosen for it.
     */
    #[Locked]
    public ?string $asked = null;

    /**
     * @var array{dimension: string, second_dimension: ?string, metrics: list<string>, filters: array<string, int|string>, startDate: string, endDate: string}|null
     */
    #[Locked]
    public ?array $settings = null;

    public static function canAccess(): bool
    {
        return app(AiAssistant::class)->isUsedFor(ReportQuestions::Purpose) && Gate::allows('viewAny', CustomReport::class);
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Section::make()
                        ->schema([
                            Textarea::make('question')
                                ->label('What would you like to know about your leads?')
                                ->placeholder('Which source brought the most qualified leads last month?')
                                ->helperText('The AI is sent your question and the names of your sources, products, clients, campaigns and teams. It is sent no leads and no figures. Leave out customers\' names and numbers.')
                                ->rows(2)
                                ->required()
                                ->maxLength(500),
                        ]),
                ])
                    ->livewireSubmitHandler('ask')
                    ->footer([
                        Actions::make([
                            Action::make('ask')->label('Ask')->submit('ask'),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function ask(): void
    {
        $question = trim((string) $this->form->getState()['question']);
        $this->asked = null;
        $this->settings = null;

        try {
            $this->settings = app(ReportQuestions::class)->settings($question, self::choices(), TenantContext::organization(), $this->user());
            $this->asked = $question;
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['data.question' => collect($exception->errors())->flatten()->all()]);
        }
    }

    /**
     * Keep the report under a name, opened over the same days.
     */
    public function saveReportAction(): Action
    {
        return Action::make('saveReport')
            ->label('Save as a custom report')
            ->icon(Heroicon::OutlinedBookmark)
            ->color('gray')
            ->visible(fn (): bool => $this->settings !== null && Gate::allows('create', CustomReport::class))
            ->modalDescription('It keeps the grouping, the figures and the leads it is narrowed to. The dates are chosen each time it is opened.')
            ->schema([
                TextInput::make('name')
                    ->required()
                    ->maxLength(120)
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (CustomReport::query()->where('name', trim((string) $value))->exists()) {
                            $fail('Another custom report has this name.');
                        }
                    }),
            ])
            ->modalSubmitActionLabel('Save')
            ->action(function (array $data): void {
                $report = CustomReport::query()->create([...CustomReportResource::normalise([...$this->settings ?? [], 'name' => $data['name']]), 'created_by_user_id' => Filament::auth()->id()]);

                $this->redirect(CustomReportResource::getUrl('view', ['record' => $report, 'startDate' => $this->settings['startDate'] ?? null, 'endDate' => $this->settings['endDate'] ?? null]));
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        if ($this->settings === null) {
            return ['report' => null];
        }

        $report = (new CustomReport)->fill(array_intersect_key($this->settings, array_flip(['dimension', 'second_dimension', 'metrics', 'filters'])));
        $filters = $report->reportFilters($this->settings['startDate'], $this->settings['endDate']);
        $currency = TenantContext::currency();

        return [
            'report' => $report,
            'result' => app(CustomReportBuilder::class)->run($report, $filters),
            'display' => fn (ReportMetric $metric, int|float|null $value): string => $metric->format($value, $currency),
            'reading' => [
                'Grouped by' => implode(', then ', array_map(fn (ReportDimension $dimension): string => $dimension->getLabel(), $report->dimensionList())),
                'Shows' => implode(', ', array_map(fn (ReportMetric $metric): string => $metric->getLabel(), $report->metricList())),
                'Leads received' => $filters->from->format('d M Y').' – '.$filters->until->format('d M Y'),
                'Which leads' => CustomReportResource::describeFilters($report),
            ],
        ];
    }

    /**
     * What a report can be narrowed to, as the member would choose it in a
     * custom report: only what they may see.
     *
     * @return array<string, array<int|string, string>>
     */
    private static function choices(): array
    {
        return [
            'sourceId' => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all(),
            'productId' => LoanProduct::query()->orderBy('sort_order')->pluck('name', 'id')->all(),
            'workspaceId' => ClientRequestResource::workspaceOptions(),
            'campaignId' => Dashboard::campaignOptions(),
            'channel' => collect(LeadChannel::cases())->mapWithKeys(fn (LeadChannel $channel): array => [$channel->value => $channel->getLabel()])->all(),
            'team' => Dashboard::teamOptions(),
        ];
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
