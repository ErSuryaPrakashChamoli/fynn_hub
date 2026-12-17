<?php

namespace App\Filament\Resources\MarketingCampaigns\RelationManagers;

use App\Enums\MarketingChannelKind;
use App\Filament\Support\DomainRules;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\CreatorCampaign;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignChannel;
use App\Models\User;
use App\Services\Marketing\CrossChannelCampaigns;
use App\Services\Marketing\CrossChannelReport;
use App\Services\Platform\Entitlements;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

/**
 * The parts of a cross-channel campaign with what each spent and brought.
 * Ad campaigns, ad sets and ads come from stored spend, so their spend and
 * the leads matched to them follow from the keys the platform uses.
 */
class ChannelsRelationManager extends RelationManager
{
    protected static string $relationship = 'channels';

    protected static ?string $title = 'Parts';

    /**
     * Content items offered at most, latest first.
     */
    private const int MaxContentOptions = 200;

    /**
     * Figures per part, read once per request.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $figures = null;

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->paginated(false)
            ->columns([
                TextColumn::make('label')->label('Part')->description(fn (MarketingCampaignChannel $record): string => $record->kind->getLabel())->wrap(),
                TextColumn::make('spend')
                    ->label('Spend or fees')
                    ->state(fn (MarketingCampaignChannel $record): ?string => $this->money($record, 'spend'))
                    ->description(fn (MarketingCampaignChannel $record): ?string => $this->budgetText($record))
                    ->color(fn (MarketingCampaignChannel $record): ?string => ($this->figure($record, 'budget_used') ?? 0) > 100 ? 'danger' : null)
                    ->placeholder('—'),
                TextColumn::make('clicks')
                    ->state(fn (MarketingCampaignChannel $record): ?int => $this->figure($record, 'clicks'))
                    ->numeric()
                    ->description(fn (MarketingCampaignChannel $record): ?string => $this->figure($record, 'ctr') === null ? null : 'CTR '.$this->figure($record, 'ctr').'%')
                    ->placeholder('—'),
                TextColumn::make('leads')->state(fn (MarketingCampaignChannel $record): ?int => $this->figure($record, 'leads'))->numeric()->placeholder('—'),
                TextColumn::make('qualified')->state(fn (MarketingCampaignChannel $record): ?int => $this->figure($record, 'qualified'))->numeric()->placeholder('—'),
                TextColumn::make('outcomes')->label('Disbursed')->state(fn (MarketingCampaignChannel $record): ?int => $this->figure($record, 'outcomes'))->numeric()->placeholder('—'),
                TextColumn::make('detail')->state(fn (MarketingCampaignChannel $record): ?string => $this->figure($record, 'detail'))->placeholder('—'),
            ])
            ->headerActions([
                Action::make('link')
                    ->label('Add part')
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Gate::allows('create', MarketingCampaignChannel::class))
                    ->schema([
                        Select::make('kind')
                            ->options(fn (): array => collect(MarketingChannelKind::cases())
                                ->filter(fn (MarketingChannelKind $kind): bool => app(Entitlements::class)->allows($kind->feature()))
                                ->mapWithKeys(fn (MarketingChannelKind $kind): array => [$kind->value => $kind->getLabel()])
                                ->all())
                            ->required()
                            ->live(),
                        Select::make('ad')
                            ->label(fn (Get $get): string => MarketingChannelKind::tryFrom((string) $get('kind'))?->getLabel() ?? 'Ad')
                            ->options(fn (Get $get): array => ($kind = MarketingChannelKind::tryFrom((string) $get('kind'))) === null ? [] : app(CrossChannelCampaigns::class)->adOptions($this->campaign()->workspace_id, $kind))
                            ->searchable()
                            ->required()
                            ->visible(fn (Get $get): bool => MarketingChannelKind::tryFrom((string) $get('kind'))?->isAd() ?? false)
                            ->helperText('From the spend stored for this client\'s ad accounts.'),
                        TextInput::make('budget')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(999_999_999)
                            ->visible(fn (Get $get): bool => MarketingChannelKind::tryFrom((string) $get('kind'))?->isAd() ?? false)
                            ->helperText('Optional, in the ad account\'s currency.'),
                        TextInput::make('utm_campaign')
                            ->label('UTM campaign')
                            ->required()
                            ->maxLength(150)
                            ->visible(fn (Get $get): bool => $get('kind') === MarketingChannelKind::Utm->value)
                            ->helperText('As it appears in links\' utm_campaign. Case does not matter.'),
                        Select::make('campaign_id')
                            ->label('Message campaign')
                            ->options(fn (): array => Campaign::query()->where('workspace_id', $this->campaign()->workspace_id)->latest('id')->pluck('name', 'id')->all())
                            ->searchable()
                            ->required()
                            ->visible(fn (Get $get): bool => $get('kind') === MarketingChannelKind::MessageCampaign->value),
                        Select::make('creator_campaign_id')
                            ->label('Creator campaign')
                            ->options(fn (): array => CreatorCampaign::query()->where('workspace_id', $this->campaign()->workspace_id)->latest('id')->pluck('name', 'id')->all())
                            ->searchable()
                            ->required()
                            ->visible(fn (Get $get): bool => $get('kind') === MarketingChannelKind::CreatorCampaign->value),
                        Select::make('content_item_id')
                            ->label('Content')
                            ->options(fn (): array => ContentItem::query()->where('workspace_id', $this->campaign()->workspace_id)->latest('id')->limit(self::MaxContentOptions)->pluck('title', 'id')->all())
                            ->searchable()
                            ->required()
                            ->visible(fn (Get $get): bool => $get('kind') === MarketingChannelKind::Content->value),
                    ])
                    ->action(function (array $data): void {
                        $channel = DomainRules::attempt(fn (): MarketingCampaignChannel => app(CrossChannelCampaigns::class)->link($this->campaign(), MarketingChannelKind::from($data['kind']), $data, $this->user()));
                        Notification::make()->title("\"{$channel->label}\" added")->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('budget')
                    ->label('Budget')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->visible(fn (MarketingCampaignChannel $record): bool => Gate::allows('update', $record))
                    ->fillForm(fn (MarketingCampaignChannel $record): array => ['budget' => $record->budget])
                    ->schema([
                        TextInput::make('budget')->numeric()->minValue(0)->maxValue(999_999_999)->helperText('In the ad account\'s currency. Leave empty for none.'),
                    ])
                    ->modalWidth('sm')
                    ->action(function (MarketingCampaignChannel $record, array $data): void {
                        DomainRules::attempt(fn () => app(CrossChannelCampaigns::class)->setBudget($record, $data['budget'] ?? null, $this->user()));
                        Notification::make()->title('Budget saved')->success()->send();
                    }),
                Action::make('unlink')
                    ->label('Take out')
                    ->icon(Heroicon::OutlinedMinusCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Its spend and leads stop counting for this campaign. Nothing else changes.')
                    ->visible(fn (MarketingCampaignChannel $record): bool => Gate::allows('delete', $record))
                    ->action(function (MarketingCampaignChannel $record): void {
                        app(CrossChannelCampaigns::class)->unlink($record, $this->user());
                        Notification::make()->title("\"{$record->label}\" taken out")->success()->send();
                    }),
            ])
            ->emptyStateHeading('Nothing in this campaign yet')
            ->emptyStateDescription('Add the ad campaigns, ad sets or ads, UTM campaign values, message campaigns, creator campaigns and content that make it up.');
    }

    private function figure(MarketingCampaignChannel $channel, string $key): mixed
    {
        $this->figures ??= app(CrossChannelReport::class)->channels($this->campaign())->keyBy('id')->all();

        return $this->figures[$channel->getKey()][$key] ?? null;
    }

    private function money(MarketingCampaignChannel $channel, string $key): ?string
    {
        $amount = $this->figure($channel, $key);
        $currency = $this->figure($channel, 'currency');

        return $amount === null ? null : trim($currency.' '.number_format((float) $amount, 2));
    }

    private function budgetText(MarketingCampaignChannel $channel): ?string
    {
        $budget = $this->figure($channel, 'budget');

        if ($budget === null) {
            return null;
        }

        $used = $this->figure($channel, 'budget_used');

        return 'of '.number_format((float) $budget, 2).($used === null ? '' : " ({$used}%)");
    }

    private function campaign(): MarketingCampaign
    {
        $campaign = $this->getOwnerRecord();
        assert($campaign instanceof MarketingCampaign);

        return $campaign;
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
