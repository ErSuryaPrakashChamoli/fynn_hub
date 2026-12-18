<?php

namespace App\Filament\Resources\ReconciliationRuns\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ReconciliationRunInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('status')->badge()->color(fn (string $state): string => self::statusColor($state)),
                        TextEntry::make('workspace.name')->label('LMS of')->placeholder('The organization'),
                        TextEntry::make('started_at')->label('Started')->dateTime(),
                        TextEntry::make('finished_at')->label('Finished')->dateTime()->placeholder('-'),
                        TextEntry::make('triggeredBy.name')->label('Started by')->placeholder('Schedule'),
                        TextEntry::make('checked')->label('Leads checked'),
                        TextEntry::make('mismatches'),
                        TextEntry::make('updated')->label('Leads corrected'),
                        TextEntry::make('error')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]);
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'completed' => 'success',
            'running' => 'info',
            'failed' => 'danger',
            default => 'gray',
        };
    }
}
