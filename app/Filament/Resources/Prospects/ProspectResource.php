<?php

namespace App\Filament\Resources\Prospects;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Enums\ProspectSource;
use App\Enums\ProspectStage;
use App\Filament\Resources\Prospects\Pages\CreateProspect;
use App\Filament\Resources\Prospects\Pages\EditProspect;
use App\Filament\Resources\Prospects\Pages\ListProspects;
use App\Filament\Resources\Prospects\Pages\ViewProspect;
use App\Filament\Resources\Prospects\Schemas\ProspectInfolist;
use App\Filament\Resources\Prospects\Widgets\PipelineOverview;
use App\Filament\Resources\Workspaces\RelationManagers\ActivitiesRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\DocumentsRelationManager;
use App\Filament\Support\TeamMembers;
use App\Models\Prospect;
use App\Rules\SafeOutboundUrl;
use App\Services\Finance\BillingProfile;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The agency's sales pipeline of prospective clients. Only for agencies
 * whose plan includes the agency CRM. Winning a prospect creates the client.
 */
class ProspectResource extends Resource
{
    protected static ?string $model = Prospect::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFunnel;

    protected static string|UnitEnum|null $navigationGroup = 'Clients';

    protected static ?int $navigationSort = 0;

    protected static ?string $navigationLabel = 'Prospects';

    protected static ?string $recordTitleAttribute = 'company_name';

    public static function canAccess(): bool
    {
        $organization = TenantContext::organization();

        return $organization !== null
            && $organization->isAgency()
            && app(Entitlements::class)->allows(Feature::AgencyCrm, $organization)
            && parent::canAccess();
    }

    public static function getNavigationBadge(): ?string
    {
        $due = Prospect::query()->open()->where('next_follow_up_at', '<=', now())->count();

        return $due > 0 ? (string) $due : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Follow-ups due';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Company')
                    ->schema([
                        TextInput::make('company_name')->required()->maxLength(255),
                        TextInput::make('industry')->maxLength(100),
                        TextInput::make('website_url')->label('Website')->url()->maxLength(255)->rule(new SafeOutboundUrl),
                        Select::make('source')->options(ProspectSource::class)->default(ProspectSource::Referral)->required(),
                    ])
                    ->columns(2),
                Section::make('Contact')
                    ->schema([
                        TextInput::make('contact_name')->label('Name')->maxLength(150),
                        TextInput::make('contact_designation')->label('Designation')->maxLength(100),
                        TextInput::make('contact_email')->label('Email')->email()->maxLength(255),
                        TextInput::make('contact_phone')->label('Phone')->tel()->maxLength(20),
                    ])
                    ->columns(2),
                Section::make('Opportunity')
                    ->schema([
                        TextInput::make('estimated_monthly_value')->label('Expected monthly fee')->prefix(BillingProfile::currentCurrency())->numeric()->minValue(0)->maxValue(999_999_999_999),
                        TagsInput::make('services_of_interest')->label('Services of interest')->placeholder('SEO, Meta ads, content…'),
                        Select::make('owner_user_id')
                            ->label('Owner')
                            ->options(fn (): array => TeamMembers::options(Permission::ManageProspects))
                            ->searchable(),
                        DateTimePicker::make('next_follow_up_at')->label('Next follow-up')->seconds(false),
                        DatePicker::make('expected_close_on')->label('Expected to close'),
                        Textarea::make('notes')->rows(3)->maxLength(5000)->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ProspectInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('owner'))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('company_name')->label('Company')->searchable()->sortable()->description(fn (Prospect $record): ?string => $record->contact_name),
                TextColumn::make('stage')->badge()->sortable(),
                TextColumn::make('estimated_monthly_value')->label('Monthly fee')->money(BillingProfile::currentCurrency())->placeholder('—')->sortable(),
                TextColumn::make('owner.name')->label('Owner')->placeholder('—'),
                TextColumn::make('next_follow_up_at')
                    ->label('Next follow-up')
                    ->dateTime('d M Y, H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->color(fn (Prospect $record): ?string => $record->isFollowUpDue() ? 'danger' : null),
                TextColumn::make('source')->toggleable(),
                TextColumn::make('expected_close_on')->label('Expected close')->date('d M Y')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('stage')
                    ->options(ProspectStage::class)
                    ->multiple()
                    ->default(array_map(fn (ProspectStage $stage): string => $stage->value, ProspectStage::open())),
                SelectFilter::make('owner_user_id')->label('Owner')->options(fn (): array => TeamMembers::options(Permission::ManageProspects)),
                SelectFilter::make('source')->options(ProspectSource::class),
                Filter::make('follow_up_due')
                    ->label('Follow-up due')
                    ->query(fn (Builder $query) => $query->whereIn('stage', ProspectStage::open())->where('next_follow_up_at', '<=', now())),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->visible(fn (Prospect $record): bool => $record->stage->isOpen()),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            'communications' => ActivitiesRelationManager::class,
            'documents' => DocumentsRelationManager::class,
        ];
    }

    public static function getWidgets(): array
    {
        return [
            PipelineOverview::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProspects::route('/'),
            'create' => CreateProspect::route('/create'),
            'view' => ViewProspect::route('/{record}'),
            'edit' => EditProspect::route('/{record}/edit'),
        ];
    }
}
