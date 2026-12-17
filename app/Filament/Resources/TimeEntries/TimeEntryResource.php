<?php

namespace App\Filament\Resources\TimeEntries;

use App\Enums\ProjectStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\TimeEntries\Pages\ManageTimeEntries;
use App\Filament\Support\DomainRules;
use App\Models\Deliverable;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Finance\TimeTracker;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Members' timesheets: each member logs and corrects their own time;
 * finance viewers see the whole team's.
 */
class TimeEntryResource extends Resource
{
    protected static ?string $model = TimeEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = 'Clients';

    protected static ?string $navigationLabel = 'Timesheet';

    protected static ?string $modelLabel = 'time entry';

    protected static ?int $navigationSort = 5;

    /**
     * Members see their own time; finance viewers everyone's, within the
     * clients they can see (and the organization's own time when they see
     * every client).
     *
     * @return Builder<TimeEntry>
     */
    public static function getEloquentQuery(): Builder
    {
        $visible = TenantContext::workspaceIds();

        return parent::getEloquentQuery()
            ->when(
                ! Gate::allows('viewTeam', TimeEntry::class),
                fn (Builder $query) => $query->where('user_id', Auth::id()),
                fn (Builder $query) => $query->when($visible !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('user_id', Auth::id())->orWhereIn('workspace_id', $visible))),
            );
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('worked_on')
                    ->label('Day')
                    ->required()
                    ->maxDate(fn (): string => CarbonImmutable::today(TenantContext::timezone())->toDateString())
                    ->default(fn (): string => CarbonImmutable::today(TenantContext::timezone())->toDateString()),
                TextInput::make('duration')
                    ->label('Time')
                    ->placeholder('1:30')
                    ->helperText('Hours and minutes (1:30) or hours (1.5).')
                    ->required()
                    ->regex('/^\s*(\d{1,2}(:[0-5]\d)?|\d{1,2}([.,]\d{1,2})?)\s*$/')
                    ->formatStateUsing(fn (?TimeEntry $record): ?string => $record === null ? null : TimeEntry::duration($record->minutes)),
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->placeholder('None: work for the organization itself')
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('deliverable_id', null);
                        $set('project_id', null);
                    }),
                Select::make('deliverable_id')
                    ->label('Deliverable')
                    ->options(fn (Get $get): array => filled($get('workspace_id'))
                        ? Deliverable::query()->where('workspace_id', $get('workspace_id'))->latest('id')->limit(200)->pluck('title', 'id')->all()
                        : [])
                    ->searchable()
                    ->visible(fn (Get $get): bool => filled($get('workspace_id'))),
                Select::make('project_id')
                    ->label('Project')
                    ->options(fn (Get $get): array => filled($get('workspace_id')) ? self::projectOptions((int) $get('workspace_id')) : [])
                    ->searchable()
                    ->visible(fn (Get $get): bool => filled($get('workspace_id'))),
                TextInput::make('description')->maxLength(500)->columnSpanFull(),
                Toggle::make('billable')
                    ->label('Billable client work')
                    ->default(true)
                    ->visible(fn (Get $get): bool => filled($get('workspace_id'))),
            ])
            ->columns(2);
    }

    /**
     * The client's projects that are not cancelled, newest first.
     *
     * @return array<int, string>
     */
    public static function projectOptions(int $workspaceId): array
    {
        return Project::query()
            ->where('workspace_id', $workspaceId)
            ->where('status', '!=', ProjectStatus::Cancelled)
            ->latest('id')
            ->limit(200)
            ->pluck('name', 'id')
            ->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'workspace', 'deliverable', 'project']))
            ->defaultSort('worked_on', 'desc')
            ->columns([
                TextColumn::make('worked_on')->label('Day')->date('D, d M Y')->sortable(),
                TextColumn::make('user.name')->label('Member')->visible(fn (): bool => Gate::allows('viewTeam', TimeEntry::class)),
                TextColumn::make('workspace.name')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client')
                    ->placeholder('Own work')
                    ->description(fn (TimeEntry $record): ?string => $record->deliverable?->title ?? $record->project?->name),
                TextColumn::make('description')->limit(60)->placeholder('—'),
                TextColumn::make('minutes')
                    ->label('Time')
                    ->formatStateUsing(fn (int $state): string => TimeEntry::duration($state))
                    ->summarize(Sum::make()->label('Total')->formatStateUsing(fn (mixed $state): string => TimeEntry::duration((int) $state))),
                IconColumn::make('billable')->boolean(),
            ])
            ->filters([
                SelectFilter::make('user_id')
                    ->label('Member')
                    ->options(fn (): array => User::query()
                        ->whereHas('memberships', fn (Builder $query) => $query->where('organization_id', TenantContext::id()))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->visible(fn (): bool => Gate::allows('viewTeam', TimeEntry::class)),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                Filter::make('this_week')
                    ->label('This week')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereDate('worked_on', '>=', CarbonImmutable::today(TenantContext::timezone())->startOfWeek()->toDateString())),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(fn (TimeEntry $record, array $data): TimeEntry => self::save($data, $record)),
                DeleteAction::make(),
            ]);
    }

    /**
     * Logs or corrects time through the tracker, as the entry's member; a
     * refusal (a day over 24 hours, a client the member cannot see) is shown
     * as a notification and nothing is saved.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(array $data, ?TimeEntry $entry = null): TimeEntry
    {
        $member = $entry?->user ?? Auth::user();
        abort_unless($member instanceof User, 403);

        return DomainRules::attempt(fn (): TimeEntry => app(TimeTracker::class)->log($member, [...$data, 'minutes' => self::minutes((string) ($data['duration'] ?? ''))], $entry));
    }

    /**
     * "1:30", "1.5" or "1,5" as minutes.
     */
    public static function minutes(string $duration): int
    {
        $duration = trim(str_replace(',', '.', $duration));

        if (preg_match('/^(\d{1,2}):([0-5]\d)$/', $duration, $parts) === 1) {
            return (int) $parts[1] * 60 + (int) $parts[2];
        }

        return is_numeric($duration) ? (int) round((float) $duration * 60) : 0;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTimeEntries::route('/'),
        ];
    }
}
