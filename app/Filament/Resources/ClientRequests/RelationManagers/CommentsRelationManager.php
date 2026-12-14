<?php

namespace App\Filament\Resources\ClientRequests\RelationManagers;

use App\Enums\Permission;
use App\Models\ClientRequestComment;
use App\Models\User;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * The conversation, oldest first. Client users never see internal notes.
 */
class CommentsRelationManager extends RelationManager
{
    protected static string $relationship = 'comments';

    protected static ?string $title = 'Conversation';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('user')
                ->when(! $this->seesInternalNotes(), fn (Builder $query) => $query->where('is_internal', false)))
            ->defaultSort('created_at')
            ->paginated([25, 50])
            ->columns([
                TextColumn::make('user.name')
                    ->label('From')
                    ->placeholder('—')
                    ->description(fn (ClientRequestComment $record): string => $record->created_at->format('d M Y, H:i')),
                TextColumn::make('body')->label('Message')->wrap()
                    ->formatStateUsing(fn (string $state): string => nl2br(e($state)))
                    ->html(),
                TextColumn::make('is_internal')
                    ->label('')
                    ->state(fn (ClientRequestComment $record): ?string => $record->is_internal ? 'Internal note' : null)
                    ->badge()
                    ->color('warning'),
            ]);
    }

    private function seesInternalNotes(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->hasPermission(Permission::ViewClients);
    }
}
