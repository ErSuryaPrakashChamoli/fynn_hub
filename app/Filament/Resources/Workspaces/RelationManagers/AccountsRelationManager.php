<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Enums\AccountAccess;
use App\Enums\AccountPlatform;
use App\Models\ClientAccount;
use App\Rules\SafeOutboundUrl;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The client's websites, social profiles, ad accounts and analytics
 * properties, and whether the agency has access. Never store passwords
 * here: connect integrations under Integrations.
 */
class AccountsRelationManager extends RelationManager
{
    protected static string $relationship = 'accounts';

    protected static ?string $title = 'Accounts';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('platform')->options(AccountPlatform::class)->required()->searchable(),
                TextInput::make('name')->required()->maxLength(150),
                TextInput::make('url')->label('URL')->url()->maxLength(255)->rule(new SafeOutboundUrl),
                TextInput::make('handle')->maxLength(100)->prefix('@'),
                TextInput::make('external_id')->label('Account or property ID')->maxLength(100),
                Select::make('brand_id')
                    ->label('Brand')
                    ->relationship('brand', 'name', fn (Builder $query) => $query->where('workspace_id', $this->getOwnerRecord()->getKey())),
                Select::make('access_status')->label('Agency access')->options(AccountAccess::class)->default(AccountAccess::Requested)->required(),
                Select::make('owned_by')->options(['client' => 'Client', 'agency' => 'Agency'])->default('client')->required(),
                Textarea::make('notes')->rows(2)->maxLength(1000)->helperText('Never store passwords here.')->columnSpanFull(),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('brand'))
            ->defaultSort('platform')
            ->columns([
                TextColumn::make('platform')->badge()->color('gray'),
                TextColumn::make('name')->searchable()->url(fn (ClientAccount $record): ?string => $record->url, shouldOpenInNewTab: true),
                TextColumn::make('handle')->placeholder('—')->formatStateUsing(fn (string $state): string => '@'.ltrim($state, '@')),
                TextColumn::make('brand.name')->label('Brand')->placeholder('—')->toggleable(),
                TextColumn::make('access_status')->label('Access')->badge(),
                TextColumn::make('access_verified_at')->label('Verified')->since()->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('access_status')->label('Access')->options(AccountAccess::class),
            ])
            ->headerActions([
                CreateAction::make(),
            ])
            ->recordActions([
                Action::make('verifyAccess')
                    ->label('Access verified')
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('success')
                    ->authorize('update')
                    ->requiresConfirmation()
                    ->modalDescription('Confirm that the agency can sign in to this account today.')
                    ->action(function (ClientAccount $record): void {
                        $record->update(['access_status' => AccountAccess::Granted, 'access_verified_at' => now()]);
                        Notification::make()->title('Access recorded as verified')->success()->send();
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
