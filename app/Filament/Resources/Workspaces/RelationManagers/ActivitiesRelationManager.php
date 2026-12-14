<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Enums\ClientActivityType;
use App\Models\ClientActivity;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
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
use Illuminate\Support\Facades\Auth;

/**
 * The agency's log of calls, meetings, emails, messages and notes with a
 * client or prospect, with follow-ups. Internal only.
 */
class ActivitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'activities';

    protected static ?string $title = 'Communications';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('type')->options(ClientActivityType::class)->default(ClientActivityType::Call)->required(),
                DateTimePicker::make('occurred_at')->label('When')->default(now())->maxDate(now()->addDay())->required(),
                TextInput::make('subject')->required()->maxLength(200)->columnSpanFull(),
                Textarea::make('body')->label('Notes')->rows(4)->maxLength(5000)->columnSpanFull(),
                DatePicker::make('follow_up_on')->label('Follow up on'),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('subject')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('occurred_at')->label('When')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('subject')->searchable()->description(fn (ClientActivity $record): ?string => str($record->body)->limit(80)->toString() ?: null)->wrap(),
                TextColumn::make('user.name')->label('By')->placeholder('—'),
                TextColumn::make('follow_up_on')
                    ->label('Follow up')
                    ->date('d M Y')
                    ->placeholder('—')
                    ->description(fn (ClientActivity $record): ?string => $record->follow_up_done_at === null ? null : 'Done')
                    ->color(fn (ClientActivity $record): ?string => $record->follow_up_on !== null && $record->follow_up_done_at === null && ! $record->follow_up_on->isFuture() ? 'danger' : null),
            ])
            ->filters([
                SelectFilter::make('type')->options(ClientActivityType::class),
                Filter::make('follow_up_pending')
                    ->label('Follow-up pending')
                    ->query(fn (Builder $query) => $query->whereNotNull('follow_up_on')->whereNull('follow_up_done_at')),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Log communication')
                    ->mutateDataUsing(fn (array $data): array => [...$data, 'user_id' => Auth::id()]),
            ])
            ->recordActions([
                Action::make('followUpDone')
                    ->label('Follow-up done')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->authorize('update')
                    ->visible(fn (ClientActivity $record): bool => $record->follow_up_on !== null && $record->follow_up_done_at === null)
                    ->action(fn (ClientActivity $record) => $record->update(['follow_up_done_at' => now()])),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
