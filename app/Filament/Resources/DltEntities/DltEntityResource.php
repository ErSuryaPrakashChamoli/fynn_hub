<?php

namespace App\Filament\Resources\DltEntities;

use App\Enums\Feature;
use App\Enums\SmsCategory;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\DltEntities\Pages\CreateDltEntity;
use App\Filament\Resources\DltEntities\Pages\EditDltEntity;
use App\Filament\Resources\DltEntities\Pages\ListDltEntities;
use App\Models\DltEntity;
use App\Models\SmsHeader;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * Each client's (or the organisation's own) registration for Indian
 * commercial SMS: the principal entity ID, its sender headers, and the
 * links and call-back numbers it registered as calls to action. SMS
 * templates name one of these headers.
 */
class DltEntityResource extends Resource
{
    protected static ?string $model = DltEntity::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 11;

    protected static ?string $navigationLabel = 'SMS registration (DLT)';

    protected static ?string $modelLabel = 'DLT entity';

    protected static ?string $pluralModelLabel = 'DLT entities';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::MarketingAutomation) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->required()
                    ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions()))
                    ->disabledOn('edit'),
                TextInput::make('name')->label('Registered business name')->required()->maxLength(150),
                TextInput::make('entity_id')
                    ->label('Principal entity ID')
                    ->required()
                    ->regex('/^[0-9]{10,30}$/')
                    ->validationMessages(['regex' => 'The entity ID is the number the DLT platform gave the business.'])
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('organization_id', TenantContext::id()))
                    ->helperText('As shown on the operator\'s DLT platform.'),
                TagsInput::make('registered_links')
                    ->label('Registered links')
                    ->placeholder('https://www.example.com/offers')
                    ->nestedRecursiveRules(['regex:/^https?:\/\/[^\s]+$/i', 'max:255'])
                    ->helperText('The web and app links registered on DLT as calls to action. A {#url#} or {#urlott#} variable may hold only these links or pages under them.')
                    ->columnSpanFull(),
                TagsInput::make('registered_numbers')
                    ->label('Registered call-back numbers')
                    ->placeholder('18001234567')
                    ->nestedRecursiveRules(['regex:/^\+?[0-9 ]{5,20}$/'])
                    ->helperText('The numbers registered on DLT. A {#cbn#} variable may hold only these.')
                    ->columnSpanFull(),
                Repeater::make('headers')
                    ->relationship()
                    ->label('Sender headers')
                    ->schema([
                        TextInput::make('header')
                            ->required()
                            ->regex('/^[A-Za-z0-9]{6}$/')
                            ->validationMessages(['regex' => 'A header is 6 letters or digits, as registered.'])
                            ->distinct()
                            ->unique(SmsHeader::class, 'header', ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('organization_id', TenantContext::id()))
                            ->dehydrateStateUsing(fn (?string $state): string => mb_strtoupper(trim((string) $state))),
                        Select::make('category')
                            ->options(SmsCategory::class)
                            ->required()
                            ->helperText('Marketing goes through promotional headers; messages about an enquiry through service or transactional ones.'),
                        Toggle::make('is_active')->label('Active')->default(true)->inline(false),
                    ])
                    ->columns(3)
                    ->minItems(1)
                    ->deletable(fn (string $operation): bool => $operation === 'create')
                    ->addActionLabel('Add header')
                    ->helperText('Switch a header off instead of removing it: templates registered under it keep their history.')
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'headers']))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (DltEntity $record): string => 'Entity ID '.$record->entity_id),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('headers')
                    ->label('Headers')
                    ->state(fn (DltEntity $record): array => $record->headers->map(fn (SmsHeader $header): string => $header->header.' · '.$header->category->getLabel().($header->is_active ? '' : ' (off)'))->all())
                    ->badge()
                    ->color('gray'),
                TextColumn::make('registered_links')->label('Links')->state(fn (DltEntity $record): int => count($record->registered_links ?? []))->numeric(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDltEntities::route('/'),
            'create' => CreateDltEntity::route('/create'),
            'edit' => EditDltEntity::route('/{record}/edit'),
        ];
    }
}
