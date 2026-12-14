<?php

namespace App\Filament\Resources\LeadSources\Schemas;

use App\Enums\LeadChannel;
use App\Enums\SourceDriver;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class LeadSourceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Source')
                    ->schema([
                        TextInput::make('name')->required()->maxLength(255),
                        TextInput::make('code')
                            ->required()
                            ->alphaDash()
                            ->maxLength(50)
                            ->unique(ignoreRecord: true)
                            ->disabledOn('edit')
                            ->helperText('A permanent identifier used in reports and APIs.'),
                        Select::make('channel')->options(LeadChannel::class)->required(),
                        Select::make('driver')
                            ->label('Integration')
                            ->options(SourceDriver::class)
                            ->placeholder('None yet')
                            ->helperText('How leads from this source reach FynnHub.'),
                        Textarea::make('description')->rows(2)->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Intake and distribution')
                    ->schema([
                        Toggle::make('is_active')
                            ->label('Accept leads')
                            ->default(true)
                            ->helperText('When off, this source\'s requests get a 503 reply and are kept for a later retry.'),
                        Toggle::make('distribute_to_lms')
                            ->label('Send leads to the LMS')
                            ->default(true),
                        Toggle::make('settings.review_new_leads')
                            ->label('Hold new leads for review')
                            ->helperText('New leads wait in the review queue until someone approves them, for example from a new partner.'),
                        TagsInput::make('settings.distributable_form_types')
                            ->label('Form types sent to the LMS')
                            ->placeholder('enquiry')
                            ->helperText('Leave empty to send every form type. Other form types are stored but not sent.')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }
}
