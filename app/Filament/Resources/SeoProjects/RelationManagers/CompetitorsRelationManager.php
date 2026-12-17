<?php

namespace App\Filament\Resources\SeoProjects\RelationManagers;

use App\Filament\Support\DomainRules;
use App\Models\SeoCompetitor;
use App\Models\SeoProject;
use App\Models\User;
use App\Services\Seo\SeoProjects;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The sites a client competes with in search. Their positions come from
 * rank tracker exports imported as "Positions of" the competitor.
 */
class CompetitorsRelationManager extends RelationManager
{
    protected static string $relationship = 'competitors';

    protected static ?string $title = 'Competitors';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->maxLength(150),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('domain')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withCount(['rankings as keywords_count' => fn (Builder $rankings): Builder => $rankings->select(DB::raw('count(distinct seo_keyword_id)'))])
                ->withMax('rankings', 'date'))
            ->defaultSort('domain')
            ->columns([
                TextColumn::make('domain')->searchable()->description(fn (SeoCompetitor $record): ?string => $record->name),
                TextColumn::make('keywords_count')->label('Keywords imported')->numeric(),
                TextColumn::make('rankings_max_date')->label('Latest positions')->date('d M Y')->placeholder('None imported'),
            ])
            ->headerActions([
                Action::make('addCompetitor')
                    ->label('Add competitor')
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Gate::allows('create', SeoCompetitor::class))
                    ->schema([
                        TextInput::make('domain')->required()->maxLength(190)->placeholder('rival.com'),
                        TextInput::make('name')->maxLength(150),
                    ])
                    ->action(function (array $data): void {
                        $project = $this->getOwnerRecord();
                        assert($project instanceof SeoProject);
                        $user = Filament::auth()->user();
                        assert($user instanceof User);

                        $competitor = DomainRules::attempt(fn (): SeoCompetitor => app(SeoProjects::class)->addCompetitor($project, (string) $data['domain'], $data['name'] ?? null, $user));

                        Notification::make()->title("{$competitor->domain} added")->body('Import a rank tracker export of its domain as "Positions of" it to compare.')->success()->send();
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->modalDescription('Its imported positions are removed too.'),
            ]);
    }
}
