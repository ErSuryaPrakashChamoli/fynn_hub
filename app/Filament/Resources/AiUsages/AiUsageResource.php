<?php

namespace App\Filament\Resources\AiUsages;

use App\Enums\AiOutcome;
use App\Enums\Feature;
use App\Filament\Resources\AiUsages\Pages\ManageAiUsages;
use App\Models\AiUsage;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Every request sent to the AI service: when, by whom, for which client and
 * purpose, which model answered, the outcome and the tokens used. Read-only.
 */
class AiUsageResource extends Resource
{
    protected static ?string $model = AiUsage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'AI usage';

    protected static ?string $modelLabel = 'AI request';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::AiDrafting) && parent::canAccess();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('d M Y, H:i', timezone: TenantContext::timezone())->sortable(),
                TextColumn::make('user.name')->label('Member')->placeholder('—'),
                TextColumn::make('purpose')->formatStateUsing(fn (AiUsage $record): string => $record->purposeLabel()),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')->placeholder('—'),
                TextColumn::make('model')->description(fn (AiUsage $record): string => $record->provider)->placeholder('—'),
                TextColumn::make('outcome')->badge()->tooltip(fn (AiUsage $record): ?string => $record->error),
                TextColumn::make('input_tokens')->label('Tokens in')->numeric(),
                TextColumn::make('output_tokens')->label('Tokens out')->numeric(),
            ])
            ->filters([
                SelectFilter::make('outcome')->options(AiOutcome::class),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageAiUsages::route('/'),
        ];
    }
}
