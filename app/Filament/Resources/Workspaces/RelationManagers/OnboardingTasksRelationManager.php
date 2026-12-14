<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Models\OnboardingTask;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientOnboarding;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * The client's onboarding checklist. Ticking the last task records the
 * client as onboarded.
 */
class OnboardingTasksRelationManager extends RelationManager
{
    protected static string $relationship = 'onboardingTasks';

    protected static ?string $title = 'Onboarding';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')->required()->maxLength(200)->columnSpanFull(),
                Textarea::make('description')->rows(2)->maxLength(1000)->columnSpanFull(),
                DatePicker::make('due_on')->label('Due on'),
                TextInput::make('sort_order')->label('Position')->integer()->minValue(0)->default(fn (): int => (int) $this->getOwnerRecord()->onboardingTasks()->max('sort_order') + 1),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('completedBy'))
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->paginated(false)
            ->columns([
                IconColumn::make('completed_at')->label('Done')->boolean()->state(fn (OnboardingTask $record): bool => $record->isDone()),
                TextColumn::make('title')->description(fn (OnboardingTask $record): ?string => $record->description)->wrap(),
                TextColumn::make('due_on')->label('Due')->date('d M Y')->placeholder('—')
                    ->color(fn (OnboardingTask $record): ?string => ! $record->isDone() && $record->due_on?->isPast() ? 'danger' : null),
                TextColumn::make('completedBy.name')->label('Done by')->placeholder('—')
                    ->description(fn (OnboardingTask $record): ?string => $record->completed_at?->format('d M Y')),
            ])
            ->headerActions([
                Action::make('startChecklist')
                    ->label('Create the standard checklist')
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->authorize('create')
                    ->visible(fn (): bool => ! $this->getOwnerRecord()->onboardingTasks()->exists())
                    ->action(function (): void {
                        $workspace = $this->getOwnerRecord();
                        assert($workspace instanceof Workspace);
                        $count = app(ClientOnboarding::class)->start($workspace);
                        Notification::make()->title("{$count} onboarding tasks added")->success()->send();
                    }),
                CreateAction::make()->label('Add task'),
            ])
            ->recordActions([
                Action::make('complete')
                    ->label('Mark done')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->authorize('update')
                    ->visible(fn (OnboardingTask $record): bool => ! $record->isDone())
                    ->action(function (OnboardingTask $record): void {
                        $user = Auth::user();
                        assert($user instanceof User);
                        app(ClientOnboarding::class)->complete($record, $user);
                    }),
                Action::make('reopen')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (OnboardingTask $record): bool => $record->isDone())
                    ->action(fn (OnboardingTask $record) => app(ClientOnboarding::class)->reopen($record)),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
