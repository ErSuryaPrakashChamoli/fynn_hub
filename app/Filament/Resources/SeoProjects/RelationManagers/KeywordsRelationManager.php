<?php

namespace App\Filament\Resources\SeoProjects\RelationManagers;

use App\Enums\SeoDevice;
use App\Models\SeoCompetitor;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Services\Seo\SeoRankingReport;
use Closure;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The project's tracked keywords with their latest position, the change
 * over the last week, their group and the competitors' positions.
 */
class KeywordsRelationManager extends RelationManager
{
    protected static string $relationship = 'keywords';

    protected static ?string $title = 'Keywords';

    /**
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $report = null;

    /**
     * @var array<int, string>|null competitor ID => domain
     */
    private ?array $competitors = null;

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('keyword')
                    ->required()
                    ->maxLength(191)
                    ->dehydrateStateUsing(fn (string $state): string => mb_strtolower(trim($state)))
                    ->rules([
                        fn (Get $get, ?SeoKeyword $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                            $device = $get('device') instanceof SeoDevice ? $get('device')->value : (string) $get('device');
                            $isTracked = SeoKeyword::query()
                                ->where('seo_project_id', $this->getOwnerRecord()->getKey())
                                ->where('keyword', mb_strtolower(trim((string) $value)))
                                ->where('location', trim((string) $get('location')))
                                ->where('device', $device)
                                ->when($record !== null, fn (Builder $query): Builder => $query->whereKeyNot($record?->getKey()))
                                ->exists();

                            if ($isTracked) {
                                $fail('This keyword is already tracked for that location and device.');
                            }
                        },
                    ]),
                TextInput::make('location')->maxLength(100)->placeholder('Anywhere')->dehydrateStateUsing(fn (?string $state): string => trim((string) $state)),
                Select::make('device')->options(SeoDevice::class)->default(SeoDevice::Desktop->value)->required(),
                TextInput::make('target_url')->label('Page meant to rank')->url()->maxLength(500),
                TextInput::make('group')
                    ->maxLength(100)
                    ->datalist(fn (): array => $this->groupOptions())
                    ->helperText('A topic, service or page the keyword belongs to, to compare groups.')
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? trim($state) : null),
                Toggle::make('is_active')->label('Tracked')->helperText('Keywords no longer tracked keep their history but leave the report.')->default(true),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('keyword')
            ->defaultSort('keyword')
            ->columns([
                TextColumn::make('keyword')->searchable()->color(fn (SeoKeyword $record): ?string => $record->is_active ? null : 'gray')->description(fn (SeoKeyword $record): string => trim($record->device->getLabel().($record->location === '' ? '' : ' · '.$record->location))),
                TextColumn::make('position')->state(fn (SeoKeyword $record): ?float => $this->row($record)['position'] ?? null)->placeholder('Not ranking')
                    ->description(fn (SeoKeyword $record): ?string => $this->row($record)['date'] ?? null),
                TextColumn::make('change')
                    ->label('7-day change')
                    ->state(fn (SeoKeyword $record): ?float => $this->row($record)['change'] ?? null)
                    ->formatStateUsing(fn (float $state): string => $state > 0 ? '▲ '.$state : ($state < 0 ? '▼ '.abs($state) : '–'))
                    ->color(fn (?float $state): ?string => match (true) {
                        $state === null || $state === 0.0 => null,
                        $state > 0 => 'success',
                        default => 'danger',
                    })
                    ->placeholder('—'),
                TextColumn::make('group')->sortable()->placeholder('—')->toggleable(),
                TextColumn::make('best')->label('Best')->state(fn (SeoKeyword $record): ?float => $this->row($record)['best'] ?? null)->placeholder('—'),
                TextColumn::make('competitors')
                    ->label('Competitors')
                    ->state(fn (SeoKeyword $record): array => collect($this->competitors())
                        ->map(fn (string $domain, int $id): string => $domain.': '.(isset($this->row($record)['competitors'][$id]) ? $this->row($record)['competitors'][$id] : '—'))
                        ->values()
                        ->all())
                    ->listWithLineBreaks()
                    ->visible(fn (): bool => $this->competitors() !== [])
                    ->toggleable(),
                TextColumn::make('rank_last_error')
                    ->label('Daily check')
                    ->state(fn (SeoKeyword $record): ?string => $record->rank_last_error ?? ($record->rank_task_id === null ? null : 'Waiting for the result'))
                    ->color(fn (SeoKeyword $record): string => filled($record->rank_last_error) ? 'danger' : 'gray')
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable()
                    ->visible(fn (): bool => $this->getOwnerRecord() instanceof SeoProject && $this->getOwnerRecord()->checksRankings()),
                TextColumn::make('url')->label('Ranking page')->state(fn (SeoKeyword $record): ?string => $this->row($record)['url'] ?? $record->target_url)->limit(50)->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('group')->options(fn (): array => array_combine($this->groupOptions(), $this->groupOptions())),
            ])
            ->headerActions([
                CreateAction::make()->label('Track keyword'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->modalDescription('Its ranking history is removed too.'),
            ])
            ->toolbarActions([
                BulkAction::make('setGroup')
                    ->label('Set group')
                    ->icon(Heroicon::OutlinedTag)
                    ->visible(fn (): bool => Gate::allows('update', $this->getOwnerRecord()))
                    ->schema([
                        TextInput::make('group')->maxLength(100)->datalist(fn (): array => $this->groupOptions())->helperText('Leave empty to take the keywords out of their group.'),
                    ])
                    ->action(function (Collection $records, array $data): void {
                        $group = filled($data['group'] ?? null) ? trim((string) $data['group']) : null;
                        $records->each(fn (SeoKeyword $keyword) => $keyword->update(['group' => $group]));

                        Notification::make()->title($group === null ? "{$records->count()} keywords taken out of their group" : "{$records->count()} keywords put in \"{$group}\"")->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /**
     * @return list<string>
     */
    private function groupOptions(): array
    {
        return SeoKeyword::query()
            ->where('seo_project_id', $this->getOwnerRecord()->getKey())
            ->whereNotNull('group')
            ->distinct()
            ->orderBy('group')
            ->pluck('group')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function competitors(): array
    {
        $project = $this->getOwnerRecord();
        assert($project instanceof SeoProject);

        return $this->competitors ??= $project->competitors()->orderBy('domain')->get()->mapWithKeys(fn (SeoCompetitor $competitor): array => [$competitor->getKey() => $competitor->domain])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(SeoKeyword $keyword): array
    {
        if ($this->report === null) {
            $project = $this->getOwnerRecord();
            assert($project instanceof SeoProject);

            $this->report = app(SeoRankingReport::class)->keywords($project)->keyBy('keyword_id')->all();
        }

        return $this->report[$keyword->getKey()] ?? [];
    }
}
