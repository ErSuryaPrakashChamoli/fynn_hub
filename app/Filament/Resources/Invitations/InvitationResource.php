<?php

namespace App\Filament\Resources\Invitations;

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Invitations\Pages\ManageInvitations;
use App\Filament\Support\RoleChoices;
use App\Models\Invitation;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Platform\MembershipManager;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Emailed invitations to join the organization. Each one holds a seat until
 * it is accepted, revoked or expires.
 */
class InvitationResource extends Resource
{
    protected static ?string $model = Invitation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'email';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('email')->email()->required()->maxLength(255),
                Select::make('role')
                    ->options(fn (): array => RoleChoices::roleOptions())
                    ->default(UserRole::Analyst->value)
                    ->required()
                    ->live(),
                RoleChoices::customRoleField(),
                Select::make('workspace_access')
                    ->options(WorkspaceAccess::class)
                    ->default(WorkspaceAccess::All)
                    ->required()
                    ->live(),
                Select::make('workspaces')
                    ->multiple()
                    ->options(fn (): array => Workspace::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all())
                    ->visible(fn (Get $get): bool => in_array($get('workspace_access'), [WorkspaceAccess::Selected, WorkspaceAccess::Selected->value], true))
                    ->required(fn (Get $get): bool => in_array($get('workspace_access'), [WorkspaceAccess::Selected, WorkspaceAccess::Selected->value], true)),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('email')
            ->modifyQueryUsing(fn ($query) => $query->with(['inviter', 'customRole']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('email')->searchable(),
                TextColumn::make('role')
                    ->state(fn (Invitation $record): string => $record->roleLabel())
                    ->badge(),
                TextColumn::make('status')
                    ->state(fn (Invitation $record): string => $record->statusLabel())
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Pending' => 'warning',
                        'Accepted' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('inviter.name')->label('Invited by')->placeholder('—'),
                TextColumn::make('expires_at')->label('Expires')->since(),
                TextColumn::make('created_at')->label('Sent')->since(),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Invitation $record): bool => $record->isPending())
                    ->authorize('create')
                    ->action(function (Invitation $record): void {
                        /** @var User $actor */
                        $actor = Filament::auth()->user();
                        app(MembershipManager::class)->revoke($record, $actor);

                        Notification::make()->title('Invitation revoked')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageInvitations::route('/'),
        ];
    }
}
