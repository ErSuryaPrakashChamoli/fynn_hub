<?php

namespace App\Filament\Resources\UtmLinks;

use App\Enums\Feature;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\UtmLinks\Pages\CreateUtmLink;
use App\Filament\Resources\UtmLinks\Pages\ListUtmLinks;
use App\Models\UtmLink;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The UTM builder: campaign links with consistent source, medium and
 * campaign names, kept for reuse. Website analytics and cost per lead read
 * these tags.
 */
class UtmLinkResource extends Resource
{
    protected static ?string $model = UtmLink::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'Campaign links';

    protected static ?string $modelLabel = 'campaign link';

    /**
     * @var list<string>
     */
    public const array Sources = ['google', 'facebook', 'instagram', 'linkedin', 'youtube', 'whatsapp', 'newsletter', 'partner'];

    /**
     * @var list<string>
     */
    public const array Mediums = ['cpc', 'paid-social', 'social', 'email', 'sms', 'referral', 'display', 'qr'];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::WebsiteAnalytics) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->required()
                    ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions())),
                TextInput::make('name')->required()->maxLength(150)->placeholder('Diwali home loan offer – Instagram'),
                TextInput::make('base_url')->label('Page')->url()->required()->maxLength(1000)->placeholder('https://www.example.com/home-loans')->live(onBlur: true)->columnSpanFull(),
                TextInput::make('utm_source')->label('Source')->required()->maxLength(150)->datalist(self::Sources)->live(onBlur: true)
                    ->helperText('Where the link is placed: google, facebook, newsletter…'),
                TextInput::make('utm_medium')->label('Medium')->required()->maxLength(150)->datalist(self::Mediums)->live(onBlur: true)
                    ->helperText('The kind of traffic: cpc, paid-social, email…'),
                TextInput::make('utm_campaign')->label('Campaign')->required()->maxLength(150)->live(onBlur: true)
                    ->helperText('For ads, use the ad campaign\'s ID or exact name so its leads count toward its cost per lead.'),
                TextInput::make('utm_content')->label('Content')->maxLength(150)->live(onBlur: true)->helperText('Optional: which ad or link, for A/B tests.'),
                TextInput::make('utm_term')->label('Term')->maxLength(150)->live(onBlur: true)->helperText('Optional: the paid keyword.'),
                TextEntry::make('preview')
                    ->label('Link')
                    ->state(fn (Get $get): string => filled($get('base_url')) ? UtmLink::build((string) $get('base_url'), self::parameters([
                        'utm_source' => $get('utm_source'),
                        'utm_medium' => $get('utm_medium'),
                        'utm_campaign' => $get('utm_campaign'),
                        'utm_content' => $get('utm_content'),
                        'utm_term' => $get('utm_term'),
                    ])) : '—')
                    ->fontFamily(FontFamily::Mono)
                    ->copyable()
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('workspace'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (UtmLink $record): string => "{$record->utm_source} / {$record->utm_medium} · {$record->utm_campaign}"),
                TextColumn::make('url')->label('Link')->fontFamily(FontFamily::Mono)->limit(70)->copyable()->copyMessage('Link copied'),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('created_at')->label('Created')->date('d M Y'),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                DeleteAction::make()->modalDescription('Removes the link from this list. Links already shared keep working.'),
            ]);
    }

    /**
     * Trimmed tags; source and medium in lowercase, as analytics tools
     * treat "Facebook" and "facebook" as different sources.
     *
     * @param  array<string, mixed>  $data
     * @return array{utm_source: string, utm_medium: string, utm_campaign: string, utm_content: ?string, utm_term: ?string}
     */
    public static function parameters(array $data): array
    {
        $text = fn (string $key): ?string => trim((string) ($data[$key] ?? '')) === '' ? null : trim((string) $data[$key]);

        return [
            'utm_source' => mb_strtolower((string) $text('utm_source')),
            'utm_medium' => mb_strtolower((string) $text('utm_medium')),
            'utm_campaign' => (string) $text('utm_campaign'),
            'utm_content' => $text('utm_content'),
            'utm_term' => $text('utm_term'),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUtmLinks::route('/'),
            'create' => CreateUtmLink::route('/create'),
        ];
    }
}
