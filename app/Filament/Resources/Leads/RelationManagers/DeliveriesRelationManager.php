<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Filament\Resources\OutboundDeliveries\OutboundDeliveryResource;
use App\Filament\Resources\OutboundDeliveries\Tables\OutboundDeliveriesTable;
use App\Models\OutboundDelivery;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DeliveriesRelationManager extends RelationManager
{
    protected static string $relationship = 'deliveries';

    protected static ?string $title = 'Deliveries';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('target')->badge(),
                TextColumn::make('event'),
                TextColumn::make('status')->badge(),
                TextColumn::make('result')->label('Platform result')->badge()->placeholder('-')->tooltip(fn (OutboundDelivery $record): ?string => $record->result_detail),
                TextColumn::make('attempts')->numeric(),
                TextColumn::make('last_http_status')->label('HTTP')->placeholder('-'),
                TextColumn::make('last_error')->label('Last error')->limit(60)->placeholder('-'),
                TextColumn::make('next_attempt_at')->label('Next attempt')->since()->placeholder('-'),
                TextColumn::make('completed_at')->label('Completed')->dateTime('d M Y, H:i')->placeholder('-'),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                OutboundDeliveriesTable::retryAction(),
                Action::make('open')
                    ->label('Details')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->color('gray')
                    ->url(fn (OutboundDelivery $record): string => OutboundDeliveryResource::getUrl('view', ['record' => $record])),
            ]);
    }
}
