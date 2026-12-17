<?php

namespace Database\Factories;

use App\Enums\Permission;
use App\Models\CustomRole;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomRole>
 */
class CustomRoleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Role '.fake()->unique()->numberBetween(1, 99999),
            'description' => null,
            'permissions' => [Permission::ViewContent, Permission::ManageContent],
        ];
    }
}
