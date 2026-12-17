<?php

namespace App\Filament\Support;

use App\Enums\Feature;
use App\Enums\UserRole;
use App\Models\CustomRole;
use App\Services\Platform\Entitlements;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The role fields of the member and invitation forms: the built-in roles,
 * and "Custom role" with a choice of the organization's own roles when its
 * plan has them and it has defined at least one.
 */
class RoleChoices
{
    /**
     * @return array<string, string>
     */
    public static function roleOptions(): array
    {
        $offersCustom = app(Entitlements::class)->allows(Feature::CustomRoles) && CustomRole::query()->exists();

        return collect(UserRole::cases())
            ->reject(fn (UserRole $role): bool => $role === UserRole::Custom && ! $offersCustom)
            ->mapWithKeys(fn (UserRole $role): array => [$role->value => $role->getLabel()])
            ->all();
    }

    public static function customRoleField(): Select
    {
        return Select::make('custom_role_id')
            ->label('Which role')
            ->options(fn (): array => CustomRole::query()->orderBy('name')->pluck('name', 'id')->all())
            ->visible(fn (Get $get): bool => self::isCustom($get('role')))
            ->required(fn (Get $get): bool => self::isCustom($get('role')));
    }

    public static function isCustom(mixed $role): bool
    {
        return $role === UserRole::Custom || $role === UserRole::Custom->value;
    }

    /**
     * The custom role chosen in the form data, when the role is custom.
     *
     * @param  array<string, mixed>  $data
     */
    public static function chosenCustomRole(array $data): ?CustomRole
    {
        if (! self::isCustom($data['role'] ?? null) || blank($data['custom_role_id'] ?? null)) {
            return null;
        }

        return CustomRole::query()->find((int) $data['custom_role_id']);
    }
}
