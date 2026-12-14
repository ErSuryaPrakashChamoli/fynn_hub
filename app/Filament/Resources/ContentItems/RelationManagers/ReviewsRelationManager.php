<?php

namespace App\Filament\Resources\ContentItems\RelationManagers;

use App\Enums\Permission;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * The approval trail. Client users see the client decisions only, never
 * the agency's internal review.
 */
class ReviewsRelationManager extends RelationManager
{
    protected static string $relationship = 'reviews';

    protected static ?string $title = 'Reviews';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('reviewer')
                ->when(Auth::user()?->hasPermission(Permission::ViewContent) !== true, fn (Builder $query) => $query->visibleToClient()))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('version_number')->label('Version'),
                TextColumn::make('stage')->label('Review'),
                TextColumn::make('decision')->badge(),
                TextColumn::make('comment')->wrap()->placeholder('—'),
                TextColumn::make('reviewer.name')->label('By')->placeholder('—'),
                TextColumn::make('created_at')->label('When')->dateTime('d M Y, H:i'),
            ]);
    }
}
