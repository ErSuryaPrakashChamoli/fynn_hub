<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Support\RoleChoices;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Account')
                    ->description(fn (?User $record): ?string => self::identityLocked($record) ? 'This person also belongs to other organizations, so only they can change their name, email or password.' : null)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->disabled(fn (?User $record): bool => self::identityLocked($record)),
                        TextInput::make('email')
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->disabled(fn (?User $record): bool => self::identityLocked($record)),
                        TextInput::make('password')
                            ->password()
                            ->revealable()
                            ->rule(Password::defaults())
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->disabled(fn (?User $record): bool => self::identityLocked($record))
                            ->helperText(fn (string $operation): ?string => $operation === 'edit' ? 'Leave blank to keep the current password.' : null),
                    ])
                    ->columns(3),
                Section::make('Access in this organization')
                    ->description('Members cannot change their own role, access or status.')
                    ->schema([
                        Select::make('role')
                            ->options(fn (): array => RoleChoices::roleOptions())
                            ->required()
                            ->default(UserRole::Analyst->value)
                            ->live()
                            ->disabled(fn (?User $record): bool => self::isCurrentUser($record)),
                        RoleChoices::customRoleField()
                            ->disabled(fn (?User $record): bool => self::isCurrentUser($record)),
                        Toggle::make('is_active')
                            ->label('Active member')
                            ->helperText('Inactive members cannot open this organization.')
                            ->default(true)
                            ->disabled(fn (?User $record): bool => self::isCurrentUser($record)),
                        Select::make('workspace_access')
                            ->options(WorkspaceAccess::class)
                            ->default(WorkspaceAccess::All)
                            ->required()
                            ->live()
                            ->disabled(fn (?User $record): bool => self::isCurrentUser($record)),
                        Select::make('workspaces')
                            ->multiple()
                            ->options(fn (): array => Workspace::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all())
                            ->visible(fn (Get $get): bool => self::selected($get('workspace_access')))
                            ->required(fn (Get $get): bool => self::selected($get('workspace_access')))
                            ->disabled(fn (?User $record): bool => self::isCurrentUser($record)),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * Identity fields of a person who also belongs to another organization
     * (or administers the platform) are theirs alone to change.
     */
    public static function identityLocked(?User $record): bool
    {
        if ($record === null) {
            return false;
        }

        $actor = Auth::user();

        return ! ($actor instanceof User && $actor->isPlatformAdmin()) && ! $record->isManagedSolelyBy(TenantContext::id());
    }

    private static function selected(mixed $access): bool
    {
        return $access === WorkspaceAccess::Selected || $access === WorkspaceAccess::Selected->value;
    }

    private static function isCurrentUser(?User $record): bool
    {
        return $record !== null && $record->is(Auth::user());
    }
}
