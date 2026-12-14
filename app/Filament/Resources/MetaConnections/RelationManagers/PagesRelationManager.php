<?php

namespace App\Filament\Resources\MetaConnections\RelationManagers;

use App\Filament\Resources\MetaConnections\MetaConnectionResource;
use App\Models\MetaPage;
use App\Services\Meta\MetaConnectionManager;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Pages are found with "Discover Pages", not created by hand.
 */
class PagesRelationManager extends RelationManager
{
    protected static string $relationship = 'pages';

    protected static ?string $title = 'Facebook Pages';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('forms'))
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('page_id')->label('Page ID')->fontFamily('mono'),
                TextColumn::make('instagram_username')->label('Instagram')->prefix('@')->placeholder('-'),
                TextColumn::make('forms_count')->label('Forms')->numeric(),
                TextColumn::make('subscribed_at')->label('Subscribed')->since()->placeholder('Not subscribed'),
                TextColumn::make('last_lead_at')->label('Last lead')->since()->placeholder('Never'),
                ToggleColumn::make('is_active')
                    ->label('Active')
                    ->disabled(fn (MetaPage $record): bool => ! Gate::allows('update', $record)),
            ])
            ->recordActions([
                Action::make('subscribe')
                    ->icon(Heroicon::OutlinedBellAlert)
                    ->label(fn (MetaPage $record): string => $record->subscribed_at === null ? 'Subscribe' : 'Resubscribe')
                    ->requiresConfirmation()
                    ->modalDescription('Subscribes the FynnHub Meta app to this Page\'s leadgen webhooks.')
                    ->visible(fn (MetaPage $record): bool => Gate::allows('update', $record))
                    ->action(fn (MetaPage $record, MetaConnectionManager $meta) => MetaConnectionResource::attempt(function () use ($record, $meta): string {
                        abort_unless(Gate::allows('update', $record), 403);
                        $meta->subscribe($record);

                        return "Subscribed to {$record->name}";
                    })),
                Action::make('syncForms')
                    ->label('Sync forms')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->visible(fn (MetaPage $record): bool => Gate::allows('update', $record))
                    ->action(fn (MetaPage $record, MetaConnectionManager $meta) => MetaConnectionResource::attempt(function () use ($record, $meta): string {
                        abort_unless(Gate::allows('update', $record), 403);

                        return $meta->syncForms($record).' forms synced';
                    })),
            ]);
    }
}
