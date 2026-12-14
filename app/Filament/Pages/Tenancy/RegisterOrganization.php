<?php

namespace App\Filament\Pages\Tenancy;

use App\Enums\OperatingMode;
use App\Enums\Plan;
use App\Models\Organization;
use App\Models\User;
use App\Services\Platform\OrganizationProvisioner;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Tenancy\RegisterTenant;
use Filament\Schemas\Schema;

/**
 * Creates a new customer organization. Platform administrators only (see
 * OrganizationPolicy::create); the creator becomes its first owner and can
 * then invite the customer's own owner.
 */
class RegisterOrganization extends RegisterTenant
{
    public static function getLabel(): string
    {
        return 'Create organization';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(120),
                Select::make('operating_mode')
                    ->label('Operating mode')
                    ->options(OperatingMode::class)
                    ->default(OperatingMode::Business)
                    ->required(),
                Select::make('plan')
                    ->options(Plan::class)
                    ->default(Plan::Trial)
                    ->required(),
                Select::make('timezone')
                    ->options(fn (): array => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                    ->searchable()
                    ->default('Asia/Kolkata')
                    ->required(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRegistration(array $data): Organization
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return app(OrganizationProvisioner::class)->provision($data, owner: $user);
    }
}
