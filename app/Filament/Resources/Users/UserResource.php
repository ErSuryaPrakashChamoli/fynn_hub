<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\Schemas\UserInfolist;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Models\CustomRole;
use App\Models\Department;
use App\Models\Membership;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The members of the current organization. Users are global accounts, so
 * this resource is not tenant-owned: its query is limited to users with a
 * membership here, and each row carries that membership's role and status.
 */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $modelLabel = 'member';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return Builder<User>
     */
    public static function getEloquentQuery(): Builder
    {
        $organizationId = TenantContext::id();

        $membership = fn (string $column) => Membership::query()
            ->select($column)
            ->whereColumn('memberships.user_id', 'users.id')
            ->where('memberships.organization_id', $organizationId)
            ->limit(1);

        return parent::getEloquentQuery()
            ->whereHas('memberships', fn (Builder $query) => $query->where('organization_id', $organizationId))
            ->addSelect([
                'users.*',
                'membership_role' => $membership('role'),
                'membership_custom_role' => CustomRole::query()
                    ->select('custom_roles.name')
                    ->join('memberships', 'memberships.custom_role_id', '=', 'custom_roles.id')
                    ->whereColumn('memberships.user_id', 'users.id')
                    ->where('memberships.organization_id', $organizationId)
                    ->limit(1),
                'membership_department' => Department::query()
                    ->select('departments.name')
                    ->join('memberships', 'memberships.department_id', '=', 'departments.id')
                    ->whereColumn('memberships.user_id', 'users.id')
                    ->where('memberships.organization_id', $organizationId)
                    ->limit(1),
                'membership_active' => $membership('is_active'),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return UserForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return UserInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return UsersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'view' => ViewUser::route('/{record}'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
