<?php

namespace App\Filament\Resources\LeadSources\Schemas;

use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class LeadSourceInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('code')->fontFamily('mono'),
                        TextEntry::make('channel')->badge(),
                        TextEntry::make('driver')->label('Integration')->placeholder('None yet'),
                        IconEntry::make('is_active')->label('Accepting leads')->boolean(),
                        IconEntry::make('distribute_to_lms')->label('Sent to LMS')->boolean(),
                        TextEntry::make('settings.distributable_form_types')->label('Form types sent')->badge()->color('gray')->placeholder('All'),
                        TextEntry::make('last_lead_at')->label('Last lead')->since()->placeholder('Never'),
                        TextEntry::make('description')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]);
    }
}
