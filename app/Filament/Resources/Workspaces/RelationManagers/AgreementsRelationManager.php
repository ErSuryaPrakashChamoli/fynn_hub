<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Enums\Feature;
use App\Filament\Resources\ServiceAgreements\ServiceAgreementResource;
use App\Models\ServiceAgreement;
use App\Services\Platform\Entitlements;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The services the client bought; each opens in the agreements register.
 */
class AgreementsRelationManager extends RelationManager
{
    protected static string $relationship = 'agreements';

    protected static ?string $title = 'Services';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return app(Entitlements::class)->allows(Feature::ServiceDelivery) && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('service'))
            ->defaultSort('starts_on', 'desc')
            ->recordUrl(fn (ServiceAgreement $record): string => ServiceAgreementResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('service.name')->label('Service')->description(fn (ServiceAgreement $record): ?string => $record->package_name),
                TextColumn::make('status')->badge(),
                TextColumn::make('monthly_fee')->label('Monthly fee')->money(fn (ServiceAgreement $record): string => $record->currency)->placeholder('—'),
                TextColumn::make('commitments')
                    ->label('Per month')
                    ->state(fn (ServiceAgreement $record): string => array_sum($record->committedQuantities()).' deliverables'),
                TextColumn::make('starts_on')->label('From')->date('d M Y'),
                TextColumn::make('ends_on')->label('Until')->date('d M Y')->placeholder('Ongoing'),
            ]);
    }
}
