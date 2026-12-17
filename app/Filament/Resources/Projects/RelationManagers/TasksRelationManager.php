<?php

namespace App\Filament\Resources\Projects\RelationManagers;

use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Filament\Support\DomainRules;
use App\Filament\Support\TeamMembers;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\User;
use App\Services\Delivery\Projects;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * The project's tasks, for the delivery team only. Assignment and status
 * changes go through Projects, which checks and notifies.
 */
class TasksRelationManager extends RelationManager
{
    protected static string $relationship = 'tasks';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasPermission(Permission::ViewDelivery);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')->required()->maxLength(200)->columnSpanFull(),
                Textarea::make('description')->rows(3)->maxLength(5000)->columnSpanFull(),
                Select::make('project_milestone_id')
                    ->label('Milestone')
                    ->options(fn (): array => $this->project()->milestones()->whereNull('completed_at')->pluck('name', 'id')->all()),
                Select::make('assignee_user_id')
                    ->label('Assigned to')
                    ->options(fn (): array => TeamMembers::options(Permission::ManageDelivery))
                    ->searchable(),
                DatePicker::make('due_on')->label('Due on'),
                TextInput::make('estimated_hours')->label('Estimate (hours)')->numeric()->minValue(0)->maxValue(999),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['assignee', 'milestone']))
            ->defaultSort('due_on')
            ->columns([
                TextColumn::make('title')->searchable()->wrap(),
                TextColumn::make('milestone.name')->label('Milestone')->placeholder('—'),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('Nobody'),
                TextColumn::make('due_on')->label('Due')->date('d M Y')->sortable()->placeholder('—')
                    ->color(fn (ProjectTask $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('estimated_hours')->label('Estimate')->suffix(' h')->placeholder('—'),
                TextColumn::make('status')->badge(),
            ])
            ->filters([
                SelectFilter::make('status')->options(TaskStatus::class),
                Filter::make('mine')->label('Assigned to me')->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('assignee_user_id', Filament::auth()->id())),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Add task')
                    ->using(function (array $data): ProjectTask {
                        $assigneeId = Arr::pull($data, 'assignee_user_id');
                        $task = $this->project()->tasks()->create([...$data, 'status' => TaskStatus::ToDo]);

                        if (filled($assigneeId)) {
                            DomainRules::attempt(fn () => app(Projects::class)->assignTask($task, User::query()->find($assigneeId), $this->actor()));
                        }

                        return $task;
                    }),
            ])
            ->recordActions([
                $this->moveAction('start', 'Start', TaskStatus::InProgress, Heroicon::OutlinedPlay, 'primary', [TaskStatus::ToDo]),
                $this->moveAction('done', 'Done', TaskStatus::Done, Heroicon::OutlinedCheck, 'success', [TaskStatus::ToDo, TaskStatus::InProgress]),
                $this->moveAction('reopen', 'Reopen', TaskStatus::ToDo, Heroicon::OutlinedArrowUturnLeft, 'gray', [TaskStatus::Done, TaskStatus::Cancelled]),
                $this->moveAction('cancel', 'Cancel', TaskStatus::Cancelled, Heroicon::OutlinedXMark, 'danger', [TaskStatus::ToDo, TaskStatus::InProgress]),
                EditAction::make()
                    ->using(function (ProjectTask $record, array $data): ProjectTask {
                        $assigneeId = Arr::pull($data, 'assignee_user_id');
                        $record->update($data);

                        if ((int) $assigneeId !== (int) $record->assignee_user_id) {
                            DomainRules::attempt(fn () => app(Projects::class)->assignTask($record, filled($assigneeId) ? User::query()->find($assigneeId) : null, $this->actor()));
                        }

                        return $record;
                    }),
                DeleteAction::make(),
            ]);
    }

    /**
     * @param  list<TaskStatus>  $from
     */
    private function moveAction(string $name, string $label, TaskStatus $to, Heroicon $icon, string $color, array $from): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->authorize('update')
            ->visible(fn (ProjectTask $record): bool => in_array($record->status, $from, true))
            ->action(fn (ProjectTask $record) => DomainRules::attempt(fn () => app(Projects::class)->moveTask($record, $to, $this->actor())));
    }

    private function project(): Project
    {
        $project = $this->getOwnerRecord();
        assert($project instanceof Project);

        return $project;
    }

    private function actor(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
