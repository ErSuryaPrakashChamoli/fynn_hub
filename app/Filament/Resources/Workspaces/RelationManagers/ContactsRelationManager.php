<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Enums\Permission;
use App\Models\ClientContact;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * People at the client: decision makers, approvers, report recipients.
 * Email and phone are shown to those who manage clients or may reveal
 * contact details, and masked for everyone else.
 */
class ContactsRelationManager extends RelationManager
{
    protected static string $relationship = 'contacts';

    protected static ?string $title = 'Contacts';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(150),
                TextInput::make('designation')->maxLength(100),
                TextInput::make('email')->email()->maxLength(255),
                TextInput::make('phone')->tel()->maxLength(20),
                Toggle::make('is_primary')->label('Primary contact'),
                Toggle::make('receives_reports')->label('Receives reports'),
                Textarea::make('notes')->rows(2)->maxLength(1000)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('is_primary', 'desc')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('designation')->placeholder('—'),
                TextColumn::make('email')
                    ->state(fn (ClientContact $record): ?string => self::canReveal() ? $record->email : $record->maskedEmail())
                    ->placeholder('—'),
                TextColumn::make('phone')
                    ->state(fn (ClientContact $record): ?string => self::canReveal() ? $record->phone : $record->maskedPhone())
                    ->placeholder('—'),
                IconColumn::make('is_primary')->label('Primary')->boolean(),
                IconColumn::make('receives_reports')->label('Reports')->boolean(),
            ])
            ->headerActions([
                CreateAction::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    private static function canReveal(): bool
    {
        $user = Auth::user();

        return $user instanceof User && ($user->hasPermission(Permission::ManageClients) || $user->hasPermission(Permission::RevealContactDetails));
    }
}
