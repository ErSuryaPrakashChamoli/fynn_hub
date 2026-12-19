<?php

namespace App\Filament\Resources\OutboundDeliveries\Schemas;

use App\Enums\DeliveryStatus;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\OutboundDelivery;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The payload is not shown: it carries the customer's contact details.
 */
class OutboundDeliveryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Delivery')
                    ->schema([
                        TextEntry::make('uuid')->label('Delivery ID')->copyable()->fontFamily('mono'),
                        TextEntry::make('lead.reference')
                            ->label('Lead')
                            ->url(fn (OutboundDelivery $record): string => LeadResource::getUrl('view', ['record' => $record->lead_id])),
                        TextEntry::make('target')->badge(),
                        TextEntry::make('event'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('attempts'),
                        TextEntry::make('idempotency_key')->label('Idempotency key')->fontFamily('mono')->columnSpan(2),
                        TextEntry::make('remote_id')->label('Remote ID')->placeholder('-'),
                        TextEntry::make('first_attempted_at')->label('First attempt')->dateTime()->placeholder('-'),
                        TextEntry::make('last_attempted_at')->label('Last attempt')->dateTime()->placeholder('-'),
                        TextEntry::make('next_attempt_at')->label('Next attempt')->dateTime()->placeholder('-'),
                        TextEntry::make('completed_at')->label('Completed')->dateTime()->placeholder('-'),
                        TextEntry::make('last_http_status')->label('Last HTTP status')->placeholder('-'),
                        TextEntry::make('last_error')->label('Last error')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Platform result')
                    ->description('What Google Ads made of the conversion after taking it.')
                    ->visible(fn (OutboundDelivery $record): bool => $record->result !== null)
                    ->schema([
                        TextEntry::make('result')->hiddenLabel()->badge(),
                        TextEntry::make('result_at')->label('Result read')->dateTime()->placeholder('-'),
                        TextEntry::make('result_check_at')->label('Next look')->dateTime()->placeholder('-'),
                        TextEntry::make('result_checks')->label('Times asked'),
                        TextEntry::make('result_detail')->label('What Google says')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Attempts')
                    ->schema([
                        RepeatableEntry::make('attemptLog')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('attempt')->label('#'),
                                TextEntry::make('attempted_at')->label('When')->dateTime('d M Y, H:i:s'),
                                TextEntry::make('outcome')
                                    ->badge()
                                    ->formatStateUsing(fn (string $state): string => DeliveryStatus::tryFrom($state)?->getLabel() ?? $state)
                                    ->color(fn (string $state): string => DeliveryStatus::tryFrom($state)?->getColor() ?? 'gray'),
                                TextEntry::make('http_status')->label('HTTP')->placeholder('-'),
                                TextEntry::make('duration_ms')->label('Duration')->suffix(' ms')->placeholder('-'),
                                TextEntry::make('triggeredBy.name')->label('Manual retry by')->placeholder('-'),
                                TextEntry::make('error')->placeholder('-')->columnSpanFull(),
                            ])
                            ->columns(6),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
