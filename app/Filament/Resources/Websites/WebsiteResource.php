<?php

namespace App\Filament\Resources\Websites;

use App\Enums\Feature;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Websites\Pages\CreateWebsite;
use App\Filament\Resources\Websites\Pages\EditWebsite;
use App\Filament\Resources\Websites\Pages\ListWebsites;
use App\Filament\Resources\Websites\Pages\ViewWebsite;
use App\Filament\Resources\Websites\RelationManagers\ExperimentsRelationManager;
use App\Filament\Resources\Websites\RelationManagers\FunnelsRelationManager;
use App\Models\SeoProject;
use App\Models\Website;
use App\Services\Platform\Entitlements;
use App\Services\Website\WebsiteSnippet;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Client websites measured by the FLI snippet: install tag, funnels and
 * A/B experiments. Reports are on the Website analytics page.
 */
class WebsiteResource extends Resource
{
    protected static ?string $model = Website::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 5;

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
                    ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions()))
                    ->disabledOn('edit'),
                TextInput::make('name')->required()->maxLength(150),
                TextInput::make('domain')
                    ->label('Website address')
                    ->required()
                    ->maxLength(253)
                    ->placeholder('www.example.com')
                    ->dehydrateStateUsing(fn (?string $state): string => SeoProject::normaliseDomain((string) $state))
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $domain = SeoProject::normaliseDomain((string) $value);

                        if (preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
                            $fail('Enter the website\'s domain, e.g. www.example.com.');
                        }
                    })
                    ->helperText('Events are accepted from this domain and its subdomains, over HTTPS.'),
                TagsInput::make('allowed_origins')
                    ->label('Other origins')
                    ->placeholder('https://staging.example.net')
                    ->nestedRecursiveRules(['regex:/^https?:\/\/[A-Za-z0-9.-]+(:\d{1,5})?$/'])
                    ->helperText('Staging or preview sites on another domain, as scheme://host[:port].')
                    ->columnSpanFull(),
                Toggle::make('is_active')->label('Active')->default(true)->visibleOn('edit')
                    ->helperText('An inactive website gets no snippet and its events are refused.'),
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
                        TextEntry::make('domain')->label('Website'),
                        TextEntry::make('last_event_at')->label('Last event')->since()->placeholder('No events yet: install the snippet'),
                        TextEntry::make('is_active')->label('Status')->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Active' : 'Inactive')
                            ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                    ])
                    ->columns(4),
                Section::make('Google Analytics')
                    ->description('Figures read every night from the website\'s GA4 property, shown under Analytics.')
                    ->schema([
                        TextEntry::make('ga4_property')
                            ->label('Property')
                            ->state(fn (Website $record): ?string => $record->importsGoogleAnalytics() ? trim(($record->ga4_property_name ?? '').' ('.$record->ga4_property_id.')') : null)
                            ->placeholder('Not connected: use "Connect Google Analytics"'),
                        TextEntry::make('google_account')->label('Google account')->state(fn (Website $record): ?string => $record->googleConnection?->label())->placeholder('—'),
                        TextEntry::make('ga4_imported_at')->label('Last import')->since()->placeholder('Not yet'),
                        TextEntry::make('ga4_last_error')->label('Last problem')->color('danger')->placeholder('None')->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->collapsible(),
                Section::make('Install')
                    ->description('Paste this tag into the <head> of every page.')
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextEntry::make('install_status')->label('Last check')->badge()->placeholder('Not checked yet: use "Check installation"'),
                                TextEntry::make('install_checked_at')->label('Checked')->since()->placeholder('—'),
                                TextEntry::make('install_checked_url')->label('Page')->placeholder('—'),
                                TextEntry::make('install_detail')->hiddenLabel()->placeholder('')->columnSpanFull(),
                            ]),
                        TextEntry::make('tag')
                            ->hiddenLabel()
                            ->state(fn (Website $record): string => app(WebsiteSnippet::class)->tag($record))
                            ->fontFamily(FontFamily::Mono)
                            ->copyable(),
                        TextEntry::make('instructions')
                            ->hiddenLabel()
                            ->state(new HtmlString(implode('', [
                                '<ul class="list-disc ps-5 space-y-1 text-sm">',
                                '<li>Page views and where visitors came from (UTM tags, referring site) are recorded without further setup.</li>',
                                '<li>Calls to action: add <code>data-fli-cta="Apply now"</code> to the buttons and links to count.</li>',
                                '<li>Forms are named by <code>data-fli-form="apply"</code>, else their id or name; <code>data-fli-ignore</code> leaves one out. Only form and field names are sent, never what was typed.</li>',
                                '<li>Returning visitors are recognised only with consent: add <code>data-consent="granted"</code> to the tag, or call <code>FLI.consent(true)</code> once the visitor accepts analytics. Global Privacy Control is respected.</li>',
                                '<li>Experiments: put <code>data-fli-experiment="key"</code> on the tested content; the visitor\'s variant is set on &lt;html&gt; as <code>data-fli-key="b"</code> for your CSS. Load the tag without <code>async</code> on those pages so content does not flicker.</li>',
                                '</ul>',
                            ]))),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('workspace'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (Website $record): string => $record->domain),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('last_event_at')->label('Last event')->since()->placeholder('No events yet'),
                TextColumn::make('is_active')->label('Status')->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Active' : 'Inactive')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            'funnels' => FunnelsRelationManager::class,
            'experiments' => ExperimentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWebsites::route('/'),
            'create' => CreateWebsite::route('/create'),
            'view' => ViewWebsite::route('/{record}'),
            'edit' => EditWebsite::route('/{record}/edit'),
        ];
    }
}
