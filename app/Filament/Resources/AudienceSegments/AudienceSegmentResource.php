<?php

namespace App\Filament\Resources\AudienceSegments;

use App\Enums\Feature;
use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Filament\Resources\AudienceSegments\Pages\CreateAudienceSegment;
use App\Filament\Resources\AudienceSegments\Pages\EditAudienceSegment;
use App\Filament\Resources\AudienceSegments\Pages\ListAudienceSegments;
use App\Filament\Resources\AudienceSegments\Pages\ViewAudienceSegment;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\AudienceSegment;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Services\Marketing\AudienceResolver;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Audiences for campaigns: the people behind a client's leads that match
 * a few rules. Worked out when a campaign starts, so always current.
 */
class AudienceSegmentResource extends Resource
{
    protected static ?string $model = AudienceSegment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Audiences';

    protected static ?string $modelLabel = 'audience';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::MarketingAutomation) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->required()
                            ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions()))
                            ->disabledOn('edit'),
                        TextInput::make('name')->required()->maxLength(150),
                        Textarea::make('description')->maxLength(500)->rows(2)->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Who is included')
                    ->description('People with at least one enquiry for this client that matches every rule you set. Leave a rule empty to ignore it. Enquiries rejected as junk never count.')
                    ->statePath('rules')
                    ->schema(self::ruleFields())
                    ->columns(3)
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    /**
     * The audience rule fields (see AudienceResolver), also used for
     * workflow entry and exit rules and conditions.
     *
     * @return list<Component>
     */
    public static function ruleFields(): array
    {
        return [
            Select::make('sources')->label('Source')->multiple()->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all()),
            Select::make('channels')->label('Channel')->multiple()->options(LeadChannel::class),
            Select::make('products')->label('Loan product')->multiple()->options(fn (): array => LoanProduct::query()->orderBy('name')->pluck('name', 'id')->all()),
            Select::make('min_milestone')->label('Reached at least')->options(LmsMilestone::class)->placeholder('Any progress'),
            Toggle::make('open_only')->label('Still open (no outcome yet)')->inline(false),
            Select::make('outcomes')->label('Outcome')->multiple()->options(LmsOutcome::class),
            TextInput::make('received_within_days')->label('Enquired in the last')->integer()->minValue(1)->maxValue(3650)->suffix('days'),
            TextInput::make('min_quality_score')->label('Quality score at least')->integer()->minValue(0)->maxValue(100),
            TagsInput::make('cities')->label('City')->placeholder('Add a city')->columnSpanFull(),
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('size')
                            ->label('People now')
                            ->state(fn (AudienceSegment $record): int => app(AudienceResolver::class)->count($record))
                            ->numeric()
                            ->helperText('Each campaign then checks consent and contact details per person.'),
                        TextEntry::make('campaigns_count')->label('Campaigns')->state(fn (AudienceSegment $record): int => $record->campaigns()->count()),
                        TextEntry::make('description')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('rules')
                            ->label('Who is included')
                            ->state(fn (AudienceSegment $record): array => AudienceResolver::describe($record->rules ?? []))
                            ->listWithLineBreaks()
                            ->bulleted()
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('workspace')->withCount('campaigns'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (AudienceSegment $record): ?string => $record->description),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('rules')
                    ->label('Who is included')
                    ->state(fn (AudienceSegment $record): string => implode(' · ', AudienceResolver::describe($record->rules ?? [])))
                    ->limit(80)
                    ->wrap(),
                TextColumn::make('campaigns_count')->label('Campaigns')->numeric(),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAudienceSegments::route('/'),
            'create' => CreateAudienceSegment::route('/create'),
            'view' => ViewAudienceSegment::route('/{record}'),
            'edit' => EditAudienceSegment::route('/{record}/edit'),
        ];
    }
}
