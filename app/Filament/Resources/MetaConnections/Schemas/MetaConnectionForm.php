<?php

namespace App\Filament\Resources\MetaConnections\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class MetaConnectionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextInput::make('name')->required()->maxLength(255)->helperText('For example "FynnEdge Business Manager".'),
                        TextInput::make('business_id')->label('Business ID')->maxLength(50)->regex('/^\d+$/'),
                        Select::make('token_type')
                            ->options([
                                'system_user' => 'System user token (recommended, does not expire)',
                                'user' => 'User token (expires after about 60 days)',
                            ])
                            ->default('system_user')
                            ->required(),
                        TextInput::make('access_token')
                            ->label('Access token')
                            ->password()
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->formatStateUsing(fn (): ?string => null)
                            ->helperText(fn (string $operation): string => $operation === 'edit'
                                ? 'Stored encrypted and never shown. Leave blank to keep the current token.'
                                : 'Stored encrypted and never shown again. Needs leads_retrieval, pages_manage_metadata, pages_show_list, pages_read_engagement and ads_read.'),
                        Toggle::make('is_active')->label('Active')->default(true),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }
}
