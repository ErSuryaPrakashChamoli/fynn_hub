<?php

namespace App\Filament\Resources\Websites\RelationManagers;

use App\Enums\WebsiteEventType;
use App\Filament\Pages\WebsiteAnalytics;
use App\Models\WebsiteFunnel;
use App\Services\Website\WebsiteGoal;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The paths visitors should take through the website, reported on the
 * Website analytics page.
 */
class FunnelsRelationManager extends RelationManager
{
    protected static string $relationship = 'funnels';

    protected static ?string $title = 'Funnels';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(150)->columnSpanFull(),
                Repeater::make('steps')
                    ->schema([
                        TextInput::make('label')->maxLength(100)->placeholder('Optional'),
                        Select::make('event')->label('Step')->options(self::goalOptions())->required()->live(),
                        TextInput::make('value')
                            ->label(fn (Get $get): string => WebsiteEventType::tryFrom((string) $get('event'))?->valueLabel() ?? 'Value')
                            ->maxLength(500)
                            ->placeholder('Any'),
                    ])
                    ->columns(3)
                    ->minItems(2)
                    ->maxItems(10)
                    ->defaultItems(2)
                    ->reorderable()
                    ->helperText('A visitor counts at a step only after reaching the step before it.')
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('steps')
                    ->label('Steps')
                    ->state(fn (WebsiteFunnel $record): string => collect((array) $record->steps)
                        ->map(fn (array $step): string => ($step['label'] ?? '') ?: WebsiteGoal::fromArray($step)->describe())
                        ->implode(' → '))
                    ->wrap(),
            ])
            ->headerActions([
                CreateAction::make()->label('Add funnel')->mutateDataUsing(fn (array $data): array => [...$data, 'steps' => array_values((array) $data['steps'])]),
            ])
            ->recordActions([
                Action::make('report')
                    ->label('Report')
                    ->icon(Heroicon::OutlinedChartBar)
                    ->url(fn (): string => WebsiteAnalytics::getUrl(['website' => $this->getOwnerRecord()->getKey()])),
                EditAction::make()->mutateDataUsing(fn (array $data): array => [...$data, 'steps' => array_values((array) $data['steps'])]),
                DeleteAction::make(),
            ]);
    }

    /**
     * @return array<string, string>
     */
    public static function goalOptions(): array
    {
        return collect(WebsiteEventType::goals())->mapWithKeys(fn (WebsiteEventType $type): array => [$type->value => $type->getLabel()])->all();
    }
}
