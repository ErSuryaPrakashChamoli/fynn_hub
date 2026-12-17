<?php

namespace App\Filament\Resources\CustomRoles;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\CustomRoles\Pages\ManageCustomRoles;
use App\Filament\Support\DomainRules;
use App\Models\CustomRole;
use App\Models\User;
use App\Services\Platform\CustomRoles;
use App\Services\Platform\Entitlements;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The organization's own roles, such as content writer or video editor,
 * built from the permission list. Saved and deleted through CustomRoles.
 */
class CustomRoleResource extends Resource
{
    protected static ?string $model = CustomRole::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Roles';

    protected static ?string $modelLabel = 'custom role';

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::CustomRoles) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(80),
                Textarea::make('description')->rows(2)->maxLength(500),
                CheckboxList::make('permissions')
                    ->options(collect(CustomRole::grantablePermissions())->mapWithKeys(fn (Permission $permission): array => [$permission->value => $permission->getLabel()])->all())
                    ->helperText('Members with this role can do exactly this. Managing the organization and its members is kept for owners and administrators.')
                    ->required()
                    ->columns(2)
                    ->bulkToggleable()
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn ($query) => $query->withCount('memberships'))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('description')->limit(60)->placeholder('—'),
                TextColumn::make('permissions')
                    ->label('Permissions')
                    ->state(fn (CustomRole $record): int => $record->permissions->count()),
                TextColumn::make('memberships_count')->label('Members')->sortable(),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data, CustomRole $record): array => [...$data, 'permissions' => $record->permissions->map(fn (Permission $permission): string => $permission->value)->all()])
                    ->using(fn (CustomRole $record, array $data): Model => self::save($record, $data)),
                Action::make('delete')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize('delete')
                    ->action(function (CustomRole $record): void {
                        DomainRules::attempt(fn () => app(CustomRoles::class)->delete($record));

                        Notification::make()->title('Role deleted')->success()->send();
                    }),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function save(?CustomRole $record, array $data): CustomRole
    {
        /** @var User $actor */
        $actor = Filament::auth()->user();

        return DomainRules::attempt(fn (): CustomRole => app(CustomRoles::class)->save(
            $record,
            (string) $data['name'],
            $data['description'] ?? null,
            array_map(fn (Permission|string $permission): Permission => $permission instanceof Permission ? $permission : Permission::from($permission), (array) ($data['permissions'] ?? [])),
            $actor,
        ));
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCustomRoles::route('/'),
        ];
    }
}
