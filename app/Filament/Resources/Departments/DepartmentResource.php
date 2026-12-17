<?php

namespace App\Filament\Resources\Departments;

use App\Filament\Resources\Departments\Pages\ManageDepartments;
use App\Filament\Support\DomainRules;
use App\Models\Department;
use App\Models\Membership;
use App\Models\User;
use App\Services\Platform\Departments;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The organization's departments and who is in each. Utilisation and
 * workload are totalled per department. Saved through Departments.
 */
class DepartmentResource extends Resource
{
    protected static ?string $model = Department::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(80),
                Select::make('head_user_id')->label('Head')->options(fn (): array => self::teamOptions())->searchable(),
                Select::make('members')
                    ->multiple()
                    ->options(fn (): array => self::teamOptions())
                    ->searchable()
                    ->helperText('A member belongs to one department: adding someone from another department moves them here.')
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('head')->withCount('memberships'))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('head.name')->label('Head')->placeholder('—'),
                TextColumn::make('memberships_count')->label('Members')->sortable(),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data, Department $record): array => [
                        ...$data,
                        'members' => $record->memberships()->pluck('user_id')->map(fn (int $id): string => (string) $id)->all(),
                    ])
                    ->using(fn (Department $record, array $data): Model => self::save($record, $data)),
                DeleteAction::make()->modalDescription('Its members stay in the organization, without a department.'),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function save(?Department $record, array $data): Department
    {
        /** @var User $actor */
        $actor = Filament::auth()->user();

        return DomainRules::attempt(fn (): Department => app(Departments::class)->save(
            $record,
            (string) $data['name'],
            $data['head_user_id'] ?? null,
            array_values((array) ($data['members'] ?? [])),
            $actor,
        ));
    }

    /**
     * @return array<int, string>
     */
    private static function teamOptions(): array
    {
        return app(Departments::class)->team()
            ->mapWithKeys(fn (Membership $membership, int $userId): array => [$userId => (string) $membership->user?->name])
            ->sort()
            ->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDepartments::route('/'),
        ];
    }
}
