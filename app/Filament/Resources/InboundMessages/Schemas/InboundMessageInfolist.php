<?php

namespace App\Filament\Resources\InboundMessages\Schemas;

use App\Filament\Resources\Leads\LeadResource;
use App\Models\InboundMessage;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InboundMessageInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Message')
                    ->schema([
                        TextEntry::make('uuid')->label('Inbox ID')->copyable()->fontFamily('mono'),
                        TextEntry::make('channel')->badge(),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('received_at')->label('Received')->dateTime(),
                        TextEntry::make('source.name')->label('Source')->placeholder('-'),
                        TextEntry::make('apiClient.name')->label('API client')->placeholder('-'),
                        TextEntry::make('event')->placeholder('-'),
                        TextEntry::make('external_id')->label('External ID')->copyable()->placeholder('-'),
                        TextEntry::make('idempotency_key')->label('Idempotency key')->placeholder('-'),
                        TextEntry::make('method'),
                        TextEntry::make('path'),
                        TextEntry::make('ip_address')->label('IP address')->placeholder('-'),
                        TextEntry::make('signature_valid')
                            ->label('Signature')
                            ->formatStateUsing(fn (?bool $state): string => match ($state) {
                                true => 'Valid',
                                false => 'Invalid',
                                default => 'Not required',
                            })
                            ->placeholder('Not required'),
                        TextEntry::make('attempts'),
                        TextEntry::make('processed_at')->label('Processed')->dateTime()->placeholder('-'),
                        TextEntry::make('available_at')->label('Held until')->dateTime()->placeholder('-'),
                        TextEntry::make('lead.reference')
                            ->label('Lead')
                            ->placeholder('-')
                            ->url(fn (InboundMessage $record): ?string => $record->lead_id === null ? null : LeadResource::getUrl('view', ['record' => $record->lead_id])),
                        TextEntry::make('body_pruned_at')->label('Body pruned')->dateTime()->placeholder('Kept'),
                        TextEntry::make('status_reason')->label('Reason')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Response sent')
                    ->schema([
                        TextEntry::make('response_status')->label('HTTP status')->placeholder('-'),
                        KeyValueEntry::make('response_body')
                            ->label('Body')
                            ->state(fn (InboundMessage $record): array => collect($record->response_body ?? [])
                                ->map(fn (mixed $value): string => is_scalar($value) || $value === null ? var_export($value, true) : (string) json_encode($value))
                                ->all()),
                    ])
                    ->collapsible()
                    ->columnSpanFull(),
                Section::make('Headers')
                    ->description('Authorization, cookies and API keys are never stored.')
                    ->schema([
                        KeyValueEntry::make('headers')->hiddenLabel(),
                    ])
                    ->collapsed()
                    ->columnSpanFull(),
            ]);
    }
}
