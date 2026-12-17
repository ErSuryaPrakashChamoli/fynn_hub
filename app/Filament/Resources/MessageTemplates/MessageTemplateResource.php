<?php

namespace App\Filament\Resources\MessageTemplates;

use App\Enums\Feature;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\WhatsAppCategory;
use App\Enums\WhatsAppParameters;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\MessageTemplates\Pages\CreateMessageTemplate;
use App\Filament\Resources\MessageTemplates\Pages\EditMessageTemplate;
use App\Filament\Resources\MessageTemplates\Pages\ListMessageTemplates;
use App\Filament\Support\DomainRules;
use App\Models\MessageTemplate;
use App\Models\SmsHeader;
use App\Models\User;
use App\Services\Marketing\CampaignManager;
use App\Services\Marketing\TemplateRegistrations;
use App\Services\Marketing\TemplateRenderer;
use App\Services\Marketing\WhatsApp\WhatsAppTemplates;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Messages written once and sent by campaigns: an email (subject and
 * body) or an SMS or WhatsApp text, with merge fields.
 */
class MessageTemplateResource extends Resource
{
    protected static ?string $model = MessageTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 9;

    protected static ?string $navigationLabel = 'Message templates';

    protected static ?string $modelLabel = 'message template';

    /**
     * The longest body each channel carries.
     *
     * @var array<string, int>
     */
    public const array BodyLimits = [
        'email' => 20000,
        'sms' => 1000,
        'whatsapp' => WhatsAppTemplates::MaxBodyLength,
    ];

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
                TextInput::make('name')->required()->maxLength(150),
                Radio::make('channel')
                    ->options(MessageChannel::class)
                    ->default(MessageChannel::Email->value)
                    ->required()
                    ->inline()
                    ->live()
                    ->disabledOn('edit'),
                Radio::make('purpose')
                    ->options(MessagePurpose::class)
                    ->default(MessagePurpose::Marketing->value)
                    ->required()
                    ->disabledOn('edit')
                    ->descriptions([
                        MessagePurpose::Marketing->value => 'Offers and news. Sent only to people who agreed to marketing on this channel, with an unsubscribe link.',
                        MessagePurpose::Service->value => 'About the person\'s own enquiry, such as documents still needed. Sent unless they refused contact.',
                    ]),
                TextInput::make('subject')
                    ->required(fn (Get $get): bool => self::channel($get) === MessageChannel::Email)
                    ->visible(fn (Get $get): bool => self::channel($get) === MessageChannel::Email)
                    ->maxLength(200)
                    ->rules([fn (): Closure => self::mergeFieldRule()])
                    ->columnSpanFull(),
                Textarea::make('body')
                    ->label('Message')
                    ->required()
                    ->rows(10)
                    ->maxLength(fn (Get $get): int => self::BodyLimits[self::channel($get)?->value ?? 'email'])
                    ->rules([fn (): Closure => self::mergeFieldRule()])
                    ->helperText('Merge fields: '.collect(TemplateRenderer::Fields)->map(fn (string $label, string $field): string => '{{'.$field.'}} '.mb_strtolower($label))->implode(', ').'. Email is sent as plain text; blank lines start a new paragraph.')
                    ->columnSpanFull(),
                TextInput::make('provider_template')
                    ->label(fn (Get $get): string => self::channel($get) === MessageChannel::WhatsApp ? 'Approved WhatsApp template name' : 'DLT template ID')
                    ->required(fn (Get $get): bool => self::channel($get) !== null && self::channel($get) !== MessageChannel::Email)
                    ->visible(fn (Get $get): bool => self::channel($get) !== null && self::channel($get) !== MessageChannel::Email)
                    ->maxLength(150)
                    ->helperText(fn (Get $get): string => self::channel($get) === MessageChannel::WhatsApp
                        ? 'As shown in WhatsApp Manager, such as loan_offer_june. Write the message above as approved, with a merge field where the approved template has a variable; WhatsApp shows the approved text with the person\'s values.'
                        : 'The text must match the template registered with the operator, or the message is refused.'),
                TextInput::make('whatsapp_language')
                    ->label('Approved language')
                    ->required(fn (Get $get): bool => self::channel($get) === MessageChannel::WhatsApp)
                    ->visible(fn (Get $get): bool => self::channel($get) === MessageChannel::WhatsApp)
                    ->maxLength(15)
                    ->placeholder('en')
                    ->helperText('The language code the template was approved in, such as en, en_US, hi or mr.'),
                Select::make('whatsapp_category')
                    ->label('Approved category')
                    ->options(WhatsAppCategory::class)
                    ->required(fn (Get $get): bool => self::channel($get) === MessageChannel::WhatsApp)
                    ->visible(fn (Get $get): bool => self::channel($get) === MessageChannel::WhatsApp)
                    ->helperText('Marketing messages need a Marketing template; messages about the person\'s own enquiry a Utility one.'),
                Select::make('whatsapp_parameters')
                    ->label('Variables in the approved template')
                    ->options(WhatsAppParameters::class)
                    ->required(fn (Get $get): bool => self::channel($get) === MessageChannel::WhatsApp)
                    ->visible(fn (Get $get): bool => self::channel($get) === MessageChannel::WhatsApp)
                    ->helperText('Named variables must have the merge fields\' names. Numbered ones are filled in the order the merge fields first appear: {{1}} the first, {{2}} the next different one. Templates with variables in their header or buttons are not supported.'),
                Select::make('sms_header_id')
                    ->label('DLT header')
                    ->options(fn (Get $get): array => self::headerOptions($get('workspace_id'), $get('purpose')))
                    ->required(fn (Get $get): bool => self::channel($get) === MessageChannel::Sms)
                    ->visible(fn (Get $get): bool => self::channel($get) === MessageChannel::Sms)
                    ->helperText('The sender ID the template is registered under, from Marketing → SMS registration (DLT). Marketing goes through promotional headers.'),
                Textarea::make('dlt_text')
                    ->label('Text as registered on DLT')
                    ->required(fn (Get $get): bool => self::channel($get) === MessageChannel::Sms)
                    ->visible(fn (Get $get): bool => self::channel($get) === MessageChannel::Sms)
                    ->rows(4)
                    ->maxLength(2000)
                    ->helperText('Copied from the DLT platform, with each variable tagged: {#alphanumeric#} (text up to 40 characters), {#numeric#}, {#url#}, {#urlott#}, {#cbn#} or {#email#}. The message must match it, with a merge field or fixed text where it has a variable; each SMS is checked before it is sent.')
                    ->columnSpanFull(),
                Toggle::make('is_active')->label('Active')->default(true)->visibleOn('edit')
                    ->helperText('Switched-off templates cannot be chosen for new campaigns.'),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('workspace')->withCount('campaigns'))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()
                    ->description(fn (MessageTemplate $record): string => $record->channel->getLabel().' · '.$record->purpose->getLabel().($record->subject !== null ? ' · '.Str::limit($record->subject, 60) : '')),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('campaigns_count')->label('Campaigns')->numeric(),
                IconColumn::make('is_active')->label('Active')->boolean(),
                TextColumn::make('updated_at')->label('Changed')->since(),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('channel')->options(MessageChannel::class),
            ])
            ->recordActions([
                Action::make('preview')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->modalHeading(fn (MessageTemplate $record): string => "Preview: {$record->name}")
                    ->modalDescription('With sample values in the merge fields.')
                    ->modalContent(fn (MessageTemplate $record) => view('filament.marketing.template-preview', [
                        'message' => app(TemplateRenderer::class)->preview($record),
                        'purpose' => $record->purpose,
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('sendTest')
                    ->label('Send test')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->color('gray')
                    ->authorize('sendTest')
                    ->visible(fn (MessageTemplate $record): bool => $record->channel === MessageChannel::Email)
                    ->requiresConfirmation()
                    ->modalDescription(fn (): string => 'Sends the email, with sample values, to '.self::user()->email.'.')
                    ->action(function (MessageTemplate $record): void {
                        DomainRules::attempt(fn () => app(CampaignManager::class)->sendTest($record, self::user()));
                        Notification::make()->title('Test email sent')->success()->send();
                    }),
                EditAction::make(),
                ReplicateAction::make()
                    ->label('Duplicate')
                    ->excludeAttributes(['campaigns_count'])
                    ->modalDescription('Makes an editable copy, for example to change a template a campaign already used.')
                    ->beforeReplicaSaved(function (MessageTemplate $replica): void {
                        $replica->name = self::copyName($replica);
                        $replica->is_active = true;
                        $replica->created_by_user_id = Filament::auth()->id();
                    })
                    ->successRedirectUrl(fn (MessageTemplate $replica): string => self::getUrl('edit', ['record' => $replica])),
                DeleteAction::make(),
            ]);
    }

    /**
     * An SMS template must carry a DLT registration its message fits; a
     * WhatsApp template the details it was approved with.
     *
     * @throws ValidationException
     */
    public static function ensureRegistered(MessageTemplate $template): void
    {
        $problems = app(TemplateRegistrations::class)->problems($template);

        if ($problems !== []) {
            throw ValidationException::withMessages(collect($problems)->mapWithKeys(fn (string $problem, string $field): array => ["data.{$field}" => $problem])->all());
        }
    }

    /**
     * Merge fields must be ones the renderer fills.
     */
    public static function mergeFieldRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $unknown = TemplateRenderer::unknownFields(is_string($value) ? $value : null);

            if ($unknown !== []) {
                $fail('Unknown merge field: '.collect($unknown)->map(fn (string $field): string => '{{'.$field.'}}')->implode(', ').'. Use one of: '.collect(array_keys(TemplateRenderer::Fields))->map(fn (string $field): string => '{{'.$field.'}}')->implode(', ').'.');
            }
        };
    }

    /**
     * "Copy of …", numbered when that name is taken in the workspace.
     */
    private static function copyName(MessageTemplate $replica): string
    {
        $base = Str::limit('Copy of '.$replica->name, 140, '');

        for ($number = 1; ; $number++) {
            $name = $number === 1 ? $base : "{$base} ({$number})";

            if (! MessageTemplate::query()->where('workspace_id', $replica->workspace_id)->where('name', $name)->exists()) {
                return $name;
            }
        }
    }

    /**
     * Active DLT headers of the client whose category fits the purpose.
     *
     * @return array<int, string>
     */
    private static function headerOptions(mixed $workspaceId, mixed $purpose): array
    {
        $purpose = $purpose instanceof MessagePurpose ? $purpose : MessagePurpose::tryFrom((string) $purpose);

        return SmsHeader::query()
            ->with('entity')
            ->where('workspace_id', (int) $workspaceId)
            ->where('is_active', true)
            ->orderBy('header')
            ->get()
            ->filter(fn (SmsHeader $header): bool => $purpose === null || $header->category->fits($purpose))
            ->mapWithKeys(fn (SmsHeader $header): array => [$header->getKey() => "{$header->header} · {$header->category->getLabel()} · {$header->entity?->name}"])
            ->all();
    }

    private static function channel(Get $get): ?MessageChannel
    {
        $channel = $get('channel');

        return $channel instanceof MessageChannel ? $channel : MessageChannel::tryFrom((string) $channel);
    }

    private static function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMessageTemplates::route('/'),
            'create' => CreateMessageTemplate::route('/create'),
            'edit' => EditMessageTemplate::route('/{record}/edit'),
        ];
    }
}
