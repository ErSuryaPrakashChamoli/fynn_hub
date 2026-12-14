<?php

namespace App\Filament\Resources\AuditLogs\Schemas;

use App\Models\AuditLog;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class AuditLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('created_at')->label('When')->dateTime(),
                        TextEntry::make('actor_type')->label('Actor type')->badge()->color('gray'),
                        TextEntry::make('actor_label')->label('Actor')->placeholder('System'),
                        TextEntry::make('action')->badge()->color('gray'),
                        TextEntry::make('description')->columnSpanFull(),
                        TextEntry::make('subject')
                            ->state(fn (AuditLog $record): ?string => $record->subject_type === null ? null : class_basename($record->subject_type).' #'.$record->subject_id)
                            ->placeholder('-'),
                        TextEntry::make('ip_address')->label('IP address')->placeholder('-'),
                        TextEntry::make('user_agent')->label('Browser')->placeholder('-')->columnSpan(2),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Details')
                    ->description('Secrets, tokens and personal data are never stored here.')
                    ->schema([
                        TextEntry::make('properties')
                            ->hiddenLabel()
                            ->state(fn (AuditLog $record): HtmlString => new HtmlString('<pre class="text-xs whitespace-pre-wrap break-all">'.e((string) json_encode($record->properties ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)).'</pre>')),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
