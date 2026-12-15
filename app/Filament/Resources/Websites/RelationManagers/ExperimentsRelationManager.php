<?php

namespace App\Filament\Resources\Websites\RelationManagers;

use App\Enums\ExperimentStatus;
use App\Enums\WebsiteEventType;
use App\Filament\Support\DomainRules;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteExperiment;
use App\Services\Website\WebsiteAnalytics;
use App\Services\Website\WebsiteExperiments;
use App\Services\Website\WebsiteGoal;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * A/B experiments on the website: defined as drafts, then started and
 * stopped; results compare each variant with the control.
 */
class ExperimentsRelationManager extends RelationManager
{
    protected static string $relationship = 'experiments';

    protected static ?string $title = 'Experiments';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(150),
                TextInput::make('key')
                    ->required()
                    ->maxLength(64)
                    ->regex(WebsiteExperiments::KeyPattern)
                    ->helperText('Used on the website: data-fli-experiment="key". Lowercase letters, digits and hyphens.')
                    ->rules([
                        fn (?WebsiteExperiment $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            $taken = WebsiteExperiment::query()
                                ->where('website_id', $this->getOwnerRecord()->getKey())
                                ->where('key', (string) $value)
                                ->when($record !== null, fn ($query) => $query->whereKeyNot($record?->getKey()))
                                ->exists();

                            if ($taken) {
                                $fail('Another experiment on this website uses this key.');
                            }
                        },
                    ]),
                Repeater::make('variants')
                    ->schema([
                        TextInput::make('key')->required()->maxLength(32)->regex(WebsiteExperiments::VariantKeyPattern)->distinct(),
                        TextInput::make('label')->required()->maxLength(100),
                        TextInput::make('weight')->label('Weight %')->required()->integer()->minValue(1)->maxValue(99),
                    ])
                    ->columns(3)
                    ->minItems(2)
                    ->maxItems(5)
                    ->default([
                        ['key' => 'a', 'label' => 'Control', 'weight' => 50],
                        ['key' => 'b', 'label' => 'Variant B', 'weight' => 50],
                    ])
                    ->helperText('The first variant is the control. Weights add up to 100.')
                    ->columnSpanFull(),
                Select::make('goal_event')->label('Conversion')->options(FunnelsRelationManager::goalOptions())->required()->live(),
                TextInput::make('goal_value')
                    ->label(fn (Get $get): string => WebsiteEventType::tryFrom($get('goal_event') instanceof WebsiteEventType ? $get('goal_event')->value : (string) $get('goal_event'))?->valueLabel() ?? 'Value')
                    ->maxLength(500)
                    ->placeholder('Any'),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->description(fn (WebsiteExperiment $record): string => $record->key),
                TextColumn::make('status')->badge(),
                TextColumn::make('variants')
                    ->state(fn (WebsiteExperiment $record): string => collect((array) $record->variants)->map(fn (array $variant): string => "{$variant['label']} {$variant['weight']}%")->implode(' · ')),
                TextColumn::make('goal')
                    ->label('Conversion')
                    ->state(fn (WebsiteExperiment $record): string => (new WebsiteGoal($record->goal_event, $record->goal_value))->describe()),
                TextColumn::make('started_at')->label('Started')->date('d M Y')->placeholder('—'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Add experiment')
                    ->mutateDataUsing(fn (array $data): array => DomainRules::attempt(fn (): array => self::prepare($data))),
            ])
            ->recordActions([
                Action::make('results')
                    ->icon(Heroicon::OutlinedChartBar)
                    ->color('gray')
                    ->visible(fn (WebsiteExperiment $record): bool => $record->status !== ExperimentStatus::Draft)
                    ->modalHeading(fn (WebsiteExperiment $record): string => "Results: {$record->name}")
                    ->modalContent(fn (WebsiteExperiment $record) => view('filament.website.experiment-results', [
                        'experiment' => $record,
                        'results' => app(WebsiteAnalytics::class)->experiment($record),
                        'minimum' => (int) config('fynnhub.website.experiment_min_visitors'),
                        'significance' => (float) config('fynnhub.website.experiment_significance'),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('start')
                    ->icon(Heroicon::OutlinedPlay)
                    ->color('success')
                    ->authorize('run')
                    ->visible(fn (WebsiteExperiment $record): bool => $record->status === ExperimentStatus::Draft)
                    ->requiresConfirmation()
                    ->modalDescription('Visitors start getting variants as soon as the snippet refreshes (within 5 minutes). The variants and conversion can no longer change.')
                    ->action(function (WebsiteExperiment $record): void {
                        DomainRules::attempt(fn () => app(WebsiteExperiments::class)->start($record, self::user()));
                        Notification::make()->title('Experiment started')->success()->send();
                    }),
                Action::make('stop')
                    ->icon(Heroicon::OutlinedStop)
                    ->color('danger')
                    ->authorize('run')
                    ->visible(fn (WebsiteExperiment $record): bool => $record->status === ExperimentStatus::Running)
                    ->requiresConfirmation()
                    ->modalDescription('Every visitor sees the control again once the snippet refreshes. The results are kept.')
                    ->action(function (WebsiteExperiment $record): void {
                        DomainRules::attempt(fn () => app(WebsiteExperiments::class)->stop($record, self::user()));
                        Notification::make()->title('Experiment stopped')->success()->send();
                    }),
                EditAction::make()->mutateDataUsing(fn (array $data): array => DomainRules::attempt(fn (): array => self::prepare($data))),
                DeleteAction::make(),
            ]);
    }

    /**
     * Check the definition and keep the variants as a list.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function prepare(array $data): array
    {
        $variants = array_values(array_map(fn (array $variant): array => [
            'key' => trim((string) ($variant['key'] ?? '')),
            'label' => trim((string) ($variant['label'] ?? '')),
            'weight' => (int) ($variant['weight'] ?? 0),
        ], (array) ($data['variants'] ?? [])));

        WebsiteExperiments::check((string) $data['key'], $variants, $data['goal_event'] ?? null);

        return [...$data, 'variants' => $variants, 'created_by_user_id' => $data['created_by_user_id'] ?? Filament::auth()->id()];
    }

    private static function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
