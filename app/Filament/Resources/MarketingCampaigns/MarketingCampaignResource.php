<?php

namespace App\Filament\Resources\MarketingCampaigns;

use App\Enums\Feature;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Creators\CreatorResource;
use App\Filament\Resources\MarketingCampaigns\Pages\CreateMarketingCampaign;
use App\Filament\Resources\MarketingCampaigns\Pages\EditMarketingCampaign;
use App\Filament\Resources\MarketingCampaigns\Pages\ListMarketingCampaigns;
use App\Filament\Resources\MarketingCampaigns\Pages\ViewMarketingCampaign;
use App\Filament\Resources\MarketingCampaigns\RelationManagers\ChannelsRelationManager;
use App\Models\MarketingCampaign;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * One campaign across ads, links, messages, creators and content, with its
 * budget, what a disbursed loan is worth, and what it cost against the
 * leads and confirmed outcomes it brought.
 */
class MarketingCampaignResource extends Resource
{
    protected static ?string $model = MarketingCampaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 0;

    protected static ?string $modelLabel = 'cross-channel campaign';

    protected static ?string $navigationLabel = 'Cross-channel campaigns';

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::PaidAds) && parent::canAccess();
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
                    ->live()
                    ->disabledOn('edit'),
                TextInput::make('name')
                    ->required()
                    ->maxLength(150)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('workspace_id', (int) $get('workspace_id')))
                    ->validationMessages(['unique' => 'This client already has a campaign with this name.']),
                DatePicker::make('starts_on')->label('Starts')->required(),
                DatePicker::make('ends_on')->label('Ends')->afterOrEqual('starts_on')->helperText('Leave empty while it runs.'),
                TextInput::make('currency')
                    ->required()
                    ->length(3)
                    ->regex('/^[A-Za-z]{3}$/')
                    ->default(fn (): string => CreatorResource::currency())
                    ->dehydrateStateUsing(fn (string $state): string => strtoupper($state))
                    ->disabledOn('edit')
                    ->helperText('Budget, outcome value and ROAS are in this currency; spend in another currency is shown apart.'),
                TextInput::make('budget')->numeric()->minValue(0)->maxValue(999_999_999)->helperText('For the whole campaign: ad spend and creator fees.'),
                TextInput::make('outcome_value_fixed')
                    ->label('Value per disbursed loan')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(999_999_999)
                    ->helperText('What one loan the LMS reports as disbursed is worth, such as your fee per loan.'),
                TextInput::make('outcome_value_percent')
                    ->label('Share of the amount disbursed')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->suffix('%')
                    ->helperText(fn (): string => 'Such as a commission on the loan. The LMS reports amounts in '.config('fynnhub.lms.amount_currency').'.'),
                Textarea::make('objective')->maxLength(500)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn (string $key): TextEntry => TextEntry::make($key)
            ->state(fn (ViewMarketingCampaign $livewire): ?float => $livewire->summary()[$key])
            ->money(fn (MarketingCampaign $record): string => $record->currency, locale: 'en_IN')
            ->placeholder('—');

        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('period')
                            ->state(fn (ViewMarketingCampaign $livewire): string => CarbonImmutable::parse($livewire->summary()['from'])->format('d M Y').' – '.CarbonImmutable::parse($livewire->summary()['until'])->format('d M Y'))
                            ->helperText(fn (MarketingCampaign $record): ?string => $record->ends_on === null ? 'Running' : null),
                        TextEntry::make('budget')->money(fn (MarketingCampaign $record): string => $record->currency, locale: 'en_IN')->placeholder('—'),
                        TextEntry::make('outcome_value')
                            ->label('A disbursed loan is worth')
                            ->state(fn (MarketingCampaign $record): string => self::outcomeValueText($record)),
                        TextEntry::make('objective')->columnSpanFull()->placeholder('—'),
                    ])
                    ->columns(4),
                Section::make('Results')
                    ->description('Spend counts the campaign\'s days and leads those received in them. A lead counts once, when the enquiry that created it matches a part of the campaign. Outcomes are loans the LMS reports as disbursed; ROAS is their value over the ad spend.')
                    ->schema([
                        $money('total_cost')
                            ->label('Cost')
                            ->helperText(fn (ViewMarketingCampaign $livewire): ?string => $livewire->summary()['budget_used'] === null ? null : $livewire->summary()['budget_used'].'% of budget')
                            ->color(fn (ViewMarketingCampaign $livewire): ?string => ($livewire->summary()['budget_used'] ?? 0) > 100 ? 'danger' : null),
                        $money('ad_spend')->label('Ad spend'),
                        $money('creator_cost')->label('Creator fees'),
                        TextEntry::make('clicks')
                            ->state(fn (ViewMarketingCampaign $livewire): int => $livewire->summary()['clicks'])
                            ->numeric()
                            ->helperText(fn (ViewMarketingCampaign $livewire): ?string => $livewire->summary()['ctr'] === null ? null : 'CTR '.$livewire->summary()['ctr'].'%'),
                        TextEntry::make('leads')->state(fn (ViewMarketingCampaign $livewire): int => $livewire->summary()['leads'])->numeric(),
                        TextEntry::make('qualified')->label('Qualified leads')->state(fn (ViewMarketingCampaign $livewire): int => $livewire->summary()['qualified'])->numeric(),
                        TextEntry::make('outcomes')
                            ->label('Disbursed loans')
                            ->state(fn (ViewMarketingCampaign $livewire): int => $livewire->summary()['outcomes'])
                            ->numeric()
                            ->helperText(fn (ViewMarketingCampaign $livewire): ?string => $livewire->summary()['disbursed'] > 0 ? config('fynnhub.lms.amount_currency').' '.number_format($livewire->summary()['disbursed'], 2).' disbursed' : null),
                        $money('outcome_value')->label('Outcome value'),
                        TextEntry::make('roas')
                            ->label('ROAS')
                            ->state(fn (ViewMarketingCampaign $livewire): ?float => $livewire->summary()['roas'])
                            ->formatStateUsing(fn (float $state): string => number_format($state, 2).'×')
                            ->placeholder('—'),
                        $money('cpl')->label('Cost per lead'),
                        $money('cpql')->label('Cost per qualified lead'),
                        $money('cost_per_outcome')->label('Cost per disbursed loan'),
                        TextEntry::make('messages')
                            ->state(fn (ViewMarketingCampaign $livewire): string => number_format($livewire->summary()['messages_sent']).' sent · '.number_format($livewire->summary()['messages_clicked']).' clicked'),
                        TextEntry::make('posts_published')->label('Posts published')->state(fn (ViewMarketingCampaign $livewire): int => $livewire->summary()['posts_published'])->numeric(),
                        TextEntry::make('notes')
                            ->hiddenLabel()
                            ->state(fn (ViewMarketingCampaign $livewire): array => $livewire->summary()['notes'])
                            ->listWithLineBreaks()
                            ->color('warning')
                            ->visible(fn (ViewMarketingCampaign $livewire): bool => $livewire->summary()['notes'] !== [])
                            ->columnSpanFull(),
                    ])
                    ->columns(4),
                Section::make('By ad')
                    ->description('Spend stored per ad, within the ad campaigns, ad sets and ads of this campaign. Spend imported per campaign has no ad detail.')
                    ->schema([
                        ViewEntry::make('ads')->hiddenLabel()->view('filament.infolists.marketing-campaign-ads'),
                    ])
                    ->collapsible(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('workspace')->withCount('channels'))
            ->defaultSort('starts_on', 'desc')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('starts_on')->label('Starts')->date('d M Y'),
                TextColumn::make('ends_on')->label('Ends')->date('d M Y')->placeholder('Running'),
                TextColumn::make('budget')->money(fn (MarketingCampaign $record): string => $record->currency, locale: 'en_IN')->placeholder('—'),
                TextColumn::make('channels_count')->label('Parts')->numeric(),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->emptyStateHeading('No cross-channel campaigns yet')
            ->emptyStateDescription('Group a client\'s ads, links, messages, creators and content into one campaign to see its cost, leads, disbursed loans and ROAS together.');
    }

    /**
     * "₹2,000 per loan + 0.5% of the amount", or "Not set".
     */
    public static function outcomeValueText(MarketingCampaign $campaign): string
    {
        $parts = array_filter([
            $campaign->outcome_value_fixed === null ? null : $campaign->currency.' '.number_format((float) $campaign->outcome_value_fixed, 2).' per loan',
            $campaign->outcome_value_percent === null ? null : rtrim(rtrim((string) $campaign->outcome_value_percent, '0'), '.').'% of the amount',
        ]);

        return $parts === [] ? 'Not set: no outcome value or ROAS' : implode(' + ', $parts);
    }

    public static function getRelations(): array
    {
        return [
            'channels' => ChannelsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMarketingCampaigns::route('/'),
            'create' => CreateMarketingCampaign::route('/create'),
            'view' => ViewMarketingCampaign::route('/{record}'),
            'edit' => EditMarketingCampaign::route('/{record}/edit'),
        ];
    }
}
