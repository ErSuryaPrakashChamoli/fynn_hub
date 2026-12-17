<?php

namespace App\Filament\Resources\Campaigns;

use App\Enums\CampaignStatus;
use App\Enums\Feature;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Filament\Resources\AudienceSegments\AudienceSegmentResource;
use App\Filament\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Resources\Campaigns\Pages\EditCampaign;
use App\Filament\Resources\Campaigns\Pages\ListCampaigns;
use App\Filament\Resources\Campaigns\Pages\ViewCampaign;
use App\Filament\Resources\Campaigns\RelationManagers\MessagesRelationManager;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\MessageTemplates\MessageTemplateResource;
use App\Filament\Resources\Publications\PublicationResource;
use App\Models\AudienceSegment;
use App\Models\Campaign;
use App\Models\MessageTemplate;
use App\Services\Marketing\Drivers\DriverRegistry;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Campaigns: one template sent once to one audience, now or at a set
 * time, with consent, unsubscribes, a weekly cap and quiet hours checked
 * for every person.
 */
class CampaignResource extends Resource
{
    protected static ?string $model = Campaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 8;

    protected static ?string $navigationLabel = 'Campaigns';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::MarketingAutomation) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        $reset = fn (Set $set) => $set('message_template_id', null);

        return $schema
            ->components([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->required()
                    ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions()))
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('message_template_id', null);
                        $set('audience_segment_id', null);
                    })
                    ->disabledOn('edit'),
                TextInput::make('name')->required()->maxLength(150),
                Radio::make('channel')
                    ->options(MessageChannel::class)
                    ->default(MessageChannel::Email->value)
                    ->required()
                    ->inline()
                    ->live()
                    ->afterStateUpdated($reset)
                    ->helperText(fn (): ?string => count(app(DriverRegistry::class)->availableChannels()) < count(MessageChannel::cases())
                        ? 'Only '.collect(app(DriverRegistry::class)->availableChannels())->map(fn (MessageChannel $channel): string => $channel->getLabel())->implode(', ').' can be sent until an SMS or WhatsApp provider is connected.'
                        : null),
                Radio::make('purpose')
                    ->options(MessagePurpose::class)
                    ->default(MessagePurpose::Marketing->value)
                    ->required()
                    ->inline()
                    ->live()
                    ->afterStateUpdated($reset),
                Select::make('message_template_id')
                    ->label('Template')
                    ->options(fn (Get $get): array => self::templateOptions($get))
                    ->in(fn (Get $get): array => array_keys(self::templateOptions($get)))
                    ->required()
                    ->helperText('Active templates for this client, channel and purpose.'),
                Select::make('audience_segment_id')
                    ->label('Audience')
                    ->options(fn (Get $get): array => self::segmentOptions($get))
                    ->in(fn (Get $get): array => array_keys(self::segmentOptions($get)))
                    ->required(),
            ])
            ->columns(2);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('status')->badge(),
                        TextEntry::make('channel'),
                        TextEntry::make('purpose'),
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('template.name')->label('Template')
                            ->url(fn (Campaign $record): ?string => $record->template === null ? null : MessageTemplateResource::getUrl('index')),
                        TextEntry::make('segment.name')->label('Audience')
                            ->url(fn (Campaign $record): ?string => $record->segment === null ? null : AudienceSegmentResource::getUrl('view', ['record' => $record->segment])),
                        TextEntry::make('scheduled_for')->label('Send at')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('Not scheduled'),
                        TextEntry::make('finished_at')->label('Finished')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—'),
                    ])
                    ->columns(4),
                Section::make('Delivery')
                    ->schema([
                        TextEntry::make('recipients')->label('People')->numeric(),
                        TextEntry::make('sent')->numeric(),
                        TextEntry::make('skipped')->numeric()->helperText('No consent, unsubscribed, no address or weekly limit reached.'),
                        TextEntry::make('failed')->numeric(),
                        TextEntry::make('clicked')
                            ->label('Clicked a link')
                            ->state(fn (Campaign $record): int => $record->messages()->whereNotNull('first_clicked_at')->count())
                            ->numeric()
                            ->helperText(fn (Campaign $record, int $state): string => $record->sent === 0 ? 'Nothing sent yet.' : number_format($state / $record->sent * 100, 1).' per 100 sent. Link scanners in some mail systems also count.')
                            ->visible(fn (Campaign $record): bool => $record->purpose === MessagePurpose::Marketing && $record->channel === MessageChannel::Email),
                        TextEntry::make('delivered')
                            ->label('Delivered')
                            ->state(fn (Campaign $record): int => $record->messages()->whereNotNull('delivered_at')->count())
                            ->numeric()
                            ->helperText('As WhatsApp reported. Read counts as delivered.')
                            ->visible(fn (Campaign $record): bool => $record->channel === MessageChannel::WhatsApp),
                        TextEntry::make('read')
                            ->label('Read')
                            ->state(fn (Campaign $record): int => $record->messages()->whereNotNull('read_at')->count())
                            ->numeric()
                            ->helperText('Only from people who share read receipts.')
                            ->visible(fn (Campaign $record): bool => $record->channel === MessageChannel::WhatsApp),
                        TextEntry::make('replied')
                            ->label('Replied')
                            ->state(fn (Campaign $record): int => $record->messages()->whereNotNull('replied_at')->count())
                            ->numeric()
                            ->visible(fn (Campaign $record): bool => $record->channel === MessageChannel::WhatsApp),
                    ])
                    ->columns(5)
                    ->visible(fn (Campaign $record): bool => $record->audience_built_at !== null),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'template', 'segment']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()
                    ->description(fn (Campaign $record): string => ($record->template?->name ?? '—').' → '.($record->segment?->name ?? '—')),
                TextColumn::make('status')->badge(),
                TextColumn::make('channel'),
                TextColumn::make('scheduled_for')->label('Send at')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—')->sortable(),
                TextColumn::make('sent')->label('Sent')
                    ->formatStateUsing(fn (Campaign $record): string => $record->audience_built_at === null ? '—' : number_format($record->sent).' of '.number_format($record->recipients)),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
            ])
            ->filters([
                SelectFilter::make('status')->options(CampaignStatus::class),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    /**
     * @return array<int, string>
     */
    public static function templateOptions(Get $get): array
    {
        return MessageTemplate::query()
            ->where('workspace_id', (int) $get('workspace_id'))
            ->where('channel', self::enumValue($get('channel')))
            ->where('purpose', self::enumValue($get('purpose')))
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function segmentOptions(Get $get): array
    {
        return AudienceSegment::query()
            ->where('workspace_id', (int) $get('workspace_id'))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    private static function enumValue(mixed $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (string) $value;
    }

    public static function getRelations(): array
    {
        return [
            'messages' => MessagesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCampaigns::route('/'),
            'create' => CreateCampaign::route('/create'),
            'view' => ViewCampaign::route('/{record}'),
            'edit' => EditCampaign::route('/{record}/edit'),
        ];
    }
}
