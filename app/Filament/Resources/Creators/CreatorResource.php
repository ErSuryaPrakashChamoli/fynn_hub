<?php

namespace App\Filament\Resources\Creators;

use App\Enums\CreatorPlatform;
use App\Enums\Feature;
use App\Filament\Resources\Creators\Pages\CreateCreator;
use App\Filament\Resources\Creators\Pages\EditCreator;
use App\Filament\Resources\Creators\Pages\ListCreators;
use App\Filament\Resources\Creators\Pages\ViewCreator;
use App\Filament\Resources\Creators\RelationManagers\AudienceRelationManager;
use App\Filament\Resources\Creators\RelationManagers\CampaignsRelationManager;
use App\Filament\Resources\Creators\RelationManagers\ProfilesRelationManager;
use App\Models\Creator;
use App\Services\Creators\CreatorProfiles;
use App\Services\Finance\BillingProfile;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * The organisation's creator (influencer) database, shared by every
 * client's campaigns. Email and phone are shown in full only to members
 * who manage marketing.
 */
class CreatorResource extends Resource
{
    protected static ?string $model = Creator::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 14;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::CreatorCampaigns) && parent::canAccess();
    }

    public static function currency(): string
    {
        $organization = TenantContext::organization();

        return $organization === null ? 'INR' : BillingProfile::for($organization)->currency;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(150),
                Select::make('platform')->label('Main platform')->options(CreatorPlatform::class)->required()->default(CreatorPlatform::Instagram->value),
                TextInput::make('handle')
                    ->required()
                    ->maxLength(100)
                    ->helperText('As on the platform, with or without "@".')
                    ->dehydrateStateUsing(fn (string $state): string => Creator::normaliseHandle($state))
                    ->rules([
                        fn (Get $get, ?Creator $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                            $platform = $get('platform') instanceof CreatorPlatform ? $get('platform')->value : (string) $get('platform');
                            $holder = CreatorProfiles::holder($platform, (string) $value, exceptCreatorId: $record?->getKey());

                            if ($holder !== null) {
                                $fail($record !== null && $holder->is($record) ? 'This is already one of the creator\'s other profiles.' : "This profile is already {$holder->name}'s.");
                            }
                        },
                    ]),
                TextInput::make('profile_url')->label('Profile link')->url()->maxLength(500),
                TextInput::make('followers')->numeric()->integer()->minValue(0)->maxValue(10_000_000_000),
                TextInput::make('niche')->maxLength(100)->placeholder('e.g. Personal finance'),
                TextInput::make('city')->maxLength(100),
                TextInput::make('languages')->maxLength(150)->placeholder('e.g. Hindi, English'),
                TextInput::make('email')->email()->maxLength(191),
                TextInput::make('phone')->tel()->maxLength(20),
                TextInput::make('usual_fee')->numeric()->minValue(0)->maxValue(999_999_999)->prefix(fn (): string => self::currency())->helperText('What they usually charge, as a guide when agreeing a fee.'),
                Toggle::make('is_active')->label('Active')->helperText('Inactive creators keep their history but cannot join new campaigns.')->default(true)->visibleOn('edit'),
                Textarea::make('notes')->maxLength(2000)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('platform')->label('Main platform'),
                        TextEntry::make('handle')->prefix('@')->url(fn (Creator $record): ?string => $record->profile_url, shouldOpenInNewTab: true),
                        TextEntry::make('followers')->numeric()->placeholder('—'),
                        TextEntry::make('usual_fee')->money(fn (): string => self::currency(), locale: 'en_IN')->placeholder('—'),
                        TextEntry::make('niche')->placeholder('—'),
                        TextEntry::make('city')->placeholder('—'),
                        TextEntry::make('languages')->placeholder('—'),
                        IconEntry::make('is_active')->label('Active')->boolean(),
                        TextEntry::make('email')
                            ->state(fn (Creator $record): ?string => Gate::allows('viewContactDetails', $record) ? $record->email : $record->maskedEmail())
                            ->placeholder('—'),
                        TextEntry::make('phone')
                            ->state(fn (Creator $record): ?string => Gate::allows('viewContactDetails', $record) ? $record->phone : $record->maskedPhone())
                            ->placeholder('—'),
                        TextEntry::make('notes')->columnSpanFull()->placeholder('—'),
                    ])
                    ->columns(4),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('collaborations'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (Creator $record): string => $record->platform->getLabel().' · @'.$record->handle),
                TextColumn::make('handle')->searchable()->hidden(),
                TextColumn::make('followers')->numeric()->sortable()->placeholder('—'),
                TextColumn::make('niche')->searchable()->placeholder('—'),
                TextColumn::make('city')->searchable()->placeholder('—'),
                TextColumn::make('usual_fee')->money(fn (): string => self::currency(), locale: 'en_IN')->sortable()->placeholder('—'),
                TextColumn::make('collaborations_count')->label('Campaigns')->numeric(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->filters([
                SelectFilter::make('platform')->options(CreatorPlatform::class),
                TernaryFilter::make('is_active')->label('Active')->default(true),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->emptyStateHeading('No creators yet')
            ->emptyStateDescription('Add the creators you work with, then add them to a client\'s creator campaign.');
    }

    public static function getRelations(): array
    {
        return [
            'campaigns' => CampaignsRelationManager::class,
            'profiles' => ProfilesRelationManager::class,
            'audience' => AudienceRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCreators::route('/'),
            'create' => CreateCreator::route('/create'),
            'view' => ViewCreator::route('/{record}'),
            'edit' => EditCreator::route('/{record}/edit'),
        ];
    }
}
