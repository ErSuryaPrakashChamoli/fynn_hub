<?php

namespace App\Filament\Resources\Assets\RelationManagers;

use App\Models\AssetVersion;
use App\Models\User;
use App\Services\Content\AssetLibrary;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every file uploaded for the asset, with its scan result. Older clean
 * versions stay downloadable.
 */
class VersionsRelationManager extends RelationManager
{
    protected static string $relationship = 'versions';

    protected static ?string $title = 'Versions';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('uploadedBy'))
            ->defaultSort('number', 'desc')
            ->columns([
                TextColumn::make('number')->label('Version')
                    ->description(fn (AssetVersion $record): ?string => $record->getKey() === $this->getOwnerRecord()->current_version_id ? 'Current' : null),
                TextColumn::make('original_name')->label('File')->wrap(),
                TextColumn::make('size')->formatStateUsing(fn (int $state): string => Number::fileSize($state, 1)),
                TextColumn::make('scan_status')->label('Scan')->badge()->description(fn (AssetVersion $record): ?string => $record->scan_detail),
                TextColumn::make('notes')->label('What changed')->placeholder('—')->wrap(),
                TextColumn::make('uploadedBy.name')->label('By')->placeholder('—'),
                TextColumn::make('created_at')->label('Uploaded')->dateTime('d M Y, H:i'),
            ])
            ->recordActions([
                Action::make('download')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->visible(fn (AssetVersion $record): bool => $record->isUsable())
                    ->action(function (AssetVersion $record): StreamedResponse {
                        $user = Auth::user();
                        assert($user instanceof User);
                        abort_unless($user->can('download', $this->getOwnerRecord()), 403);

                        return app(AssetLibrary::class)->download($this->getOwnerRecord(), $user, $record);
                    }),
            ]);
    }
}
