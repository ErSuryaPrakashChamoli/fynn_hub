<?php

namespace App\Filament\Resources\ContentItems\RelationManagers;

use App\Enums\ContentTaskKind;
use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Filament\Support\DomainRules;
use App\Filament\Support\TeamMembers;
use App\Models\ContentItem;
use App\Models\ContentTask;
use App\Models\User;
use App\Services\Content\ContentTasks;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * The item's production tasks, for the content team only. Changes go
 * through ContentTasks, which checks the stage and the assignee and
 * notifies; the item cannot go to review while one is open.
 */
class TasksRelationManager extends RelationManager
{
    protected static string $relationship = 'tasks';

    protected static ?string $title = 'Production tasks';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasPermission(Permission::ViewContent);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('kind')->options(ContentTaskKind::class)->required(),
                TextInput::make('title')->label('Detail')->maxLength(200)->placeholder('For example: 15-second cut for Reels'),
                Select::make('assignee_user_id')
                    ->label('Assigned to')
                    ->options(fn (): array => TeamMembers::options(Permission::ViewContent))
                    ->searchable(),
                DatePicker::make('due_on')->label('Due on'),
                TextInput::make('estimated_hours')->label('Estimate (hours)')->numeric()->minValue(0)->maxValue(999),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitle(fn (ContentTask $record): string => $record->label())
            ->modifyQueryUsing(fn (Builder $query) => $query->with('assignee'))
            ->defaultSort('due_on')
            ->columns([
                TextColumn::make('kind')->badge()->color('gray'),
                TextColumn::make('title')->label('Detail')->wrap()->placeholder('—'),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('Nobody'),
                TextColumn::make('due_on')->label('Due')->date('d M Y')->sortable()->placeholder('—')
                    ->color(fn (ContentTask $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('estimated_hours')->label('Estimate')->suffix(' h')->placeholder('—'),
                TextColumn::make('status')->badge(),
            ])
            ->filters([
                Filter::make('mine')->label('Assigned to me')->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('assignee_user_id', Filament::auth()->id())),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Add task')
                    ->visible(fn (): bool => $this->item()->stage->acceptsProductionWork())
                    ->using(fn (array $data): ContentTask => DomainRules::attempt(fn (): ContentTask => app(ContentTasks::class)->add(
                        $this->item(),
                        $data['kind'] instanceof ContentTaskKind ? $data['kind'] : ContentTaskKind::from($data['kind']),
                        $data['title'] ?? null,
                        filled($data['assignee_user_id'] ?? null) ? User::query()->find($data['assignee_user_id']) : null,
                        $data['due_on'] ?? null,
                        filled($data['estimated_hours'] ?? null) ? (string) $data['estimated_hours'] : null,
                        $this->actor(),
                    ))),
            ])
            ->recordActions([
                $this->moveAction('start', 'Start', TaskStatus::InProgress, Heroicon::OutlinedPlay, 'primary', [TaskStatus::ToDo]),
                $this->moveAction('done', 'Done', TaskStatus::Done, Heroicon::OutlinedCheck, 'success', [TaskStatus::ToDo, TaskStatus::InProgress]),
                $this->moveAction('reopen', 'Reopen', TaskStatus::ToDo, Heroicon::OutlinedArrowUturnLeft, 'gray', [TaskStatus::Done, TaskStatus::Cancelled]),
                $this->moveAction('cancel', 'Cancel', TaskStatus::Cancelled, Heroicon::OutlinedXMark, 'danger', [TaskStatus::ToDo, TaskStatus::InProgress]),
                EditAction::make()
                    ->visible(fn (): bool => $this->item()->stage->acceptsProductionWork())
                    ->using(function (ContentTask $record, array $data): ContentTask {
                        $assigneeId = Arr::pull($data, 'assignee_user_id');
                        $record->update(Arr::only($data, ['kind', 'title', 'due_on', 'estimated_hours']));

                        DomainRules::attempt(fn () => app(ContentTasks::class)->assign($record, filled($assigneeId) ? User::query()->find($assigneeId) : null, $this->actor()));

                        return $record;
                    }),
                DeleteAction::make()
                    ->visible(fn (): bool => $this->item()->stage->acceptsProductionWork())
                    ->using(fn (ContentTask $record) => DomainRules::attempt(fn () => app(ContentTasks::class)->delete($record))),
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
            ->authorize('move')
            ->visible(fn (ContentTask $record): bool => in_array($record->status, $from, true) && $this->item()->stage->acceptsProductionWork())
            ->action(fn (ContentTask $record) => DomainRules::attempt(fn () => app(ContentTasks::class)->move($record, $to, $this->actor())));
    }

    private function item(): ContentItem
    {
        $item = $this->getOwnerRecord();
        assert($item instanceof ContentItem);

        return $item;
    }

    private function actor(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
