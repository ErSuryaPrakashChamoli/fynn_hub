<?php

namespace App\Filament\Resources\CreatorCampaigns;

use App\Enums\CreatorCampaignStatus;
use App\Enums\Feature;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\CreatorCampaigns\Pages\CreateCreatorCampaign;
use App\Filament\Resources\CreatorCampaigns\Pages\EditCreatorCampaign;
use App\Filament\Resources\CreatorCampaigns\Pages\ListCreatorCampaigns;
use App\Filament\Resources\CreatorCampaigns\Pages\ViewCreatorCampaign;
use App\Filament\Resources\CreatorCampaigns\RelationManagers\BriefFilesRelationManager;
use App\Filament\Resources\CreatorCampaigns\RelationManagers\ContentRelationManager;
use App\Filament\Resources\CreatorCampaigns\RelationManagers\CreatorsRelationManager;
use App\Filament\Resources\Creators\CreatorResource;
use App\Models\CreatorCampaign;
use App\Services\Creators\CreatorCampaigns;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * A client's campaigns with creators: who takes part and on what terms,
 * the content they owe, and what it cost against the leads it brought.
 */
class CreatorCampaignResource extends Resource
{
    protected static ?string $model = CreatorCampaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 15;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::CreatorCampaigns) && parent::canAccess();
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
                TextInput::make('name')->required()->maxLength(150),
                DatePicker::make('starts_on')->label('Starts'),
                DatePicker::make('ends_on')->label('Ends')->afterOrEqual('starts_on'),
                TextInput::make('budget')->numeric()->minValue(0)->maxValue(999_999_999)->prefix(fn (Schema $schema): string => (string) ($schema->getRecord()?->currency ?? CreatorResource::currency())),
                TextInput::make('currency')
                    ->required()
                    ->length(3)
                    ->regex('/^[A-Za-z]{3}$/')
                    ->default(fn (): string => CreatorResource::currency())
                    ->dehydrateStateUsing(fn (string $state): string => strtoupper($state))
                    ->disabledOn('edit')
                    ->helperText('Budget and fees are in this currency.'),
                TextInput::make('tracking_code')
                    ->maxLength(50)
                    ->regex(CreatorCampaigns::CodePattern)
                    ->placeholder('Made from the name')
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? mb_strtolower(trim($state)) : null)
                    ->rules([
                        fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (filled($value) && CreatorCampaign::query()->withoutGlobalScopes()->where('organization_id', TenantContext::id())->where('tracking_code', mb_strtolower(trim((string) $value)))->exists()) {
                                $fail('Another creator campaign has this tracking code.');
                            }
                        },
                    ])
                    ->disabledOn('edit')
                    ->helperText('The UTM campaign of every creator link. Lower-case letters, digits and hyphens; fixed once created, since links carry it.'),
                TextInput::make('landing_url')->label('Landing page')->url()->maxLength(500)->helperText('Where the creators\' links lead.'),
                Textarea::make('objective')->maxLength(500)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('starts_on')->label('Starts')->date('d M Y')->placeholder('—'),
                        TextEntry::make('ends_on')->label('Ends')->date('d M Y')->placeholder('—'),
                        TextEntry::make('tracking_code')->copyable(),
                        TextEntry::make('landing_url')->label('Landing page')->url(fn (CreatorCampaign $record): ?string => $record->landing_url, shouldOpenInNewTab: true)->placeholder('—'),
                        TextEntry::make('objective')->columnSpan(2)->placeholder('—'),
                    ])
                    ->columns(4),
                Section::make('Brief')
                    ->schema([
                        TextEntry::make('brief_status')->label('Status')->badge()->placeholder('Not written'),
                        TextEntry::make('brief_version')->label('Version')->formatStateUsing(fn (int $state): ?string => $state === 0 ? null : (string) $state)->placeholder('—'),
                        TextEntry::make('brief_approved_at')
                            ->label('Approved')
                            ->dateTime('d M Y, H:i', timezone: fn (): string => TenantContext::timezone())
                            ->helperText(fn (CreatorCampaign $record): ?string => $record->briefApprovedBy?->name)
                            ->placeholder('—'),
                        TextEntry::make('brief_disclosure')->label('Disclosure on every post')->placeholder('—'),
                        TextEntry::make('brief')->hiddenLabel()->columnSpanFull()->prose()->formatStateUsing(fn (?string $state): string => nl2br(e((string) $state)))->html()->placeholder('No brief yet.'),
                    ])
                    ->columns(4)
                    ->collapsible(),
                Section::make('Results')
                    ->description('Cost is the agreed fee of signed creators. Leads count when the enquiry that created them came through a link with this campaign\'s tracking code; figures are the checked ones where a member verified them.')
                    ->schema([
                        TextEntry::make('cost')
                            ->label('Committed')
                            ->state(fn (ViewCreatorCampaign $livewire): float => $livewire->summary()['cost'])
                            ->money(fn (CreatorCampaign $record): string => $record->currency, locale: 'en_IN')
                            ->helperText(fn (CreatorCampaign $record, ViewCreatorCampaign $livewire): ?string => $livewire->summary()['budget'] === null ? null : 'of '.number_format($livewire->summary()['budget'], 2).' budget')
                            ->color(fn (ViewCreatorCampaign $livewire): ?string => $livewire->summary()['budget'] !== null && $livewire->summary()['cost'] > $livewire->summary()['budget'] ? 'danger' : null),
                        TextEntry::make('paid')->state(fn (ViewCreatorCampaign $livewire): float => $livewire->summary()['paid'])->money(fn (CreatorCampaign $record): string => $record->currency, locale: 'en_IN'),
                        TextEntry::make('leads')
                            ->state(fn (ViewCreatorCampaign $livewire): int => $livewire->summary()['leads'])
                            ->helperText(fn (ViewCreatorCampaign $livewire): ?string => $livewire->summary()['untagged_leads'] > 0 ? $livewire->summary()['untagged_leads'].' without a creator\'s code' : null),
                        TextEntry::make('qualified')->label('Qualified leads')->state(fn (ViewCreatorCampaign $livewire): int => $livewire->summary()['qualified']),
                        TextEntry::make('cpl')->label('Cost per lead')->state(fn (ViewCreatorCampaign $livewire): ?float => $livewire->summary()['cpl'])->money(fn (CreatorCampaign $record): string => $record->currency, locale: 'en_IN')->placeholder('—'),
                        TextEntry::make('cpql')->label('Cost per qualified lead')->state(fn (ViewCreatorCampaign $livewire): ?float => $livewire->summary()['cpql'])->money(fn (CreatorCampaign $record): string => $record->currency, locale: 'en_IN')->placeholder('—'),
                        TextEntry::make('content')
                            ->label('Content published')
                            ->state(fn (ViewCreatorCampaign $livewire): string => $livewire->summary()['published'].' of '.$livewire->summary()['content'])
                            ->helperText(fn (ViewCreatorCampaign $livewire): string => $livewire->summary()['verified'].' with verified figures'),
                        TextEntry::make('views')->state(fn (ViewCreatorCampaign $livewire): int => $livewire->summary()['views'])->numeric(),
                        TextEntry::make('reach')->state(fn (ViewCreatorCampaign $livewire): int => $livewire->summary()['reach'])->numeric(),
                        TextEntry::make('engagement_rate')->label('Engagement rate')->state(fn (ViewCreatorCampaign $livewire): ?float => $livewire->summary()['engagement_rate'])->suffix('%')->placeholder('—'),
                        TextEntry::make('cost_per_thousand_views')->label('Cost per 1,000 views')->state(fn (ViewCreatorCampaign $livewire): ?float => $livewire->summary()['cost_per_thousand_views'])->money(fn (CreatorCampaign $record): string => $record->currency, locale: 'en_IN')->placeholder('—'),
                        TextEntry::make('clicks')->state(fn (ViewCreatorCampaign $livewire): int => $livewire->summary()['clicks'])->numeric(),
                    ])
                    ->columns(4),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('workspace')->withCount('collaborations'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (CreatorCampaign $record): string => $record->tracking_code),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('status')->badge(),
                TextColumn::make('starts_on')->label('Starts')->date('d M Y')->placeholder('—'),
                TextColumn::make('ends_on')->label('Ends')->date('d M Y')->placeholder('—'),
                TextColumn::make('budget')->money(fn (CreatorCampaign $record): string => $record->currency, locale: 'en_IN')->placeholder('—'),
                TextColumn::make('collaborations_count')->label('Creators')->numeric(),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('status')->options(CreatorCampaignStatus::class),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->emptyStateHeading('No creator campaigns yet')
            ->emptyStateDescription('Plan a campaign for a client, then add creators from your creator database.');
    }

    public static function getRelations(): array
    {
        return [
            'creators' => CreatorsRelationManager::class,
            'content' => ContentRelationManager::class,
            'briefFiles' => BriefFilesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCreatorCampaigns::route('/'),
            'create' => CreateCreatorCampaign::route('/create'),
            'view' => ViewCreatorCampaign::route('/{record}'),
            'edit' => EditCreatorCampaign::route('/{record}/edit'),
        ];
    }
}
