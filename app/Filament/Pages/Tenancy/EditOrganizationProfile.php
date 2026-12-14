<?php

namespace App\Filament\Pages\Tenancy;

use App\Enums\OperatingMode;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Models\Organization;
use App\Models\User;
use App\Services\Platform\Entitlements;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Organization settings for owners: name, timezone, operating mode and the
 * alert address. Plan and status are platform decisions: only a platform
 * administrator can change them, and the server enforces it.
 */
class EditOrganizationProfile extends EditTenantProfile
{
    public static function getLabel(): string
    {
        return 'Organization settings';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Organization')
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(120),
                        Select::make('operating_mode')
                            ->label('Operating mode')
                            ->options(OperatingMode::class)
                            ->required(),
                        Select::make('timezone')
                            ->options(fn (): array => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                            ->searchable()
                            ->required(),
                        TextInput::make('settings.alert_email')
                            ->label('Alert email')
                            ->email()
                            ->helperText('Integration alerts go here. Leave blank to alert the owners.'),
                        TagsInput::make('settings.holidays')
                            ->label('Holidays')
                            ->placeholder('2026-12-25')
                            ->nestedRecursiveRules(['date_format:Y-m-d'])
                            ->helperText('Dates as YYYY-MM-DD. Distribution policies can apply all day or not at all on these dates; the odd-hour pool releases leads on the next working morning.')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Subscription')
                    ->schema([
                        Select::make('plan')
                            ->options(Plan::class)
                            ->required()
                            ->disabled(fn (): bool => ! self::isPlatformAdmin()),
                        Select::make('status')
                            ->options(OrganizationStatus::class)
                            ->required()
                            ->disabled(fn (): bool => ! self::isPlatformAdmin()),
                        TextEntry::make('usage')
                            ->label('Usage this month')
                            ->state(fn (Organization $record): string => self::usage($record)),
                    ])
                    ->columns(3),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! self::isPlatformAdmin()) {
            unset($data['plan'], $data['status']);
        }

        $data['settings'] = [...$this->tenant->settings ?? [], ...$data['settings'] ?? []];

        if (array_key_exists('holidays', $data['settings'])) {
            $data['settings']['holidays'] = collect((array) $data['settings']['holidays'])->map(fn (mixed $date): string => trim((string) $date))->filter()->unique()->sort()->values()->all();
        }

        return $data;
    }

    private static function isPlatformAdmin(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->isPlatformAdmin();
    }

    private static function usage(Organization $organization): string
    {
        $entitlements = app(Entitlements::class);
        $plan = $organization->plan;
        $format = fn (?int $limit): string => $limit === null ? 'unlimited' : number_format($limit);

        return sprintf(
            '%s of %s leads · %d of %s seats',
            number_format($entitlements->leadsThisMonth($organization)),
            $format($plan->limit('leads_per_month')),
            $entitlements->seatsUsed($organization),
            $format($plan->limit('seats')),
        );
    }
}
