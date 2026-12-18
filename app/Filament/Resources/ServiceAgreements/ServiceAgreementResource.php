<?php

namespace App\Filament\Resources\ServiceAgreements;

use App\Enums\AgreementStatus;
use App\Enums\ClientDocumentType;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Enums\ReportingFrequency;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\ServiceAgreements\Pages\CreateServiceAgreement;
use App\Filament\Resources\ServiceAgreements\Pages\EditServiceAgreement;
use App\Filament\Resources\ServiceAgreements\Pages\ListServiceAgreements;
use App\Filament\Resources\ServiceAgreements\Pages\ViewServiceAgreement;
use App\Filament\Resources\ServiceAgreements\Schemas\ServiceAgreementInfolist;
use App\Filament\Resources\Services\ServiceResource;
use App\Filament\Resources\Workspaces\RelationManagers\DeliverablesRelationManager;
use App\Filament\Support\TeamMembers;
use App\Models\ClientDocument;
use App\Models\Service;
use App\Models\ServiceAgreement;
use App\Services\Finance\BillingProfile;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
 * What each client bought: service, package, period, fee, monthly
 * commitments, reporting, service levels, revisions, team, extra charges
 * and exclusions. Active agreements plan each month's deliverables.
 */
class ServiceAgreementResource extends Resource
{
    protected static ?string $model = ServiceAgreement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Clients';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Service agreements';

    protected static ?string $modelLabel = 'service agreement';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::ServiceDelivery) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Agreement')
                    ->schema([
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->required()
                            ->live()
                            ->disabledOn('edit'),
                        Select::make('service_id')
                            ->label('Service')
                            ->options(fn (): array => Service::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all())
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                                $service = $state === null ? null : Service::query()->find($state);

                                if ($service === null) {
                                    return;
                                }

                                if (blank($get('monthly_fee')) && $service->default_monthly_fee !== null) {
                                    $set('monthly_fee', $service->default_monthly_fee);
                                }

                                if (blank($get('commitments'))) {
                                    $set('commitments', $service->default_commitments ?? []);
                                }
                            })
                            ->disabledOn('edit'),
                        TextInput::make('package_name')->label('Package')->maxLength(150)->placeholder('Growth, Premium…'),
                        Select::make('status')->options(AgreementStatus::class)->default(AgreementStatus::Active)->required(),
                        DatePicker::make('starts_on')->label('Starts on')->default(now()->startOfMonth())->required(),
                        DatePicker::make('ends_on')->label('Ends on')->afterOrEqual('starts_on'),
                        TextInput::make('monthly_fee')->label('Monthly fee')->numeric()->minValue(0)->maxValue(999_999_999_999),
                        Select::make('currency')->options(InvoiceResource::Currencies)->default(fn (): string => BillingProfile::currentCurrency())->required()->selectablePlaceholder(false),
                        Select::make('client_document_id')
                            ->label('Signed contract')
                            ->options(fn (Get $get): array => ClientDocument::query()
                                ->where('workspace_id', $get('workspace_id'))
                                ->whereIn('type', [ClientDocumentType::Contract, ClientDocumentType::Agreement, ClientDocumentType::StatementOfWork])
                                ->pluck('title', 'id')
                                ->all())
                            ->placeholder('None recorded'),
                    ])
                    ->columns(2),
                Section::make('Monthly deliverables')
                    ->description('Each active month gets these deliverables planned automatically.')
                    ->schema([
                        ServiceResource::commitmentsRepeater('commitments')->hiddenLabel(),
                    ]),
                Section::make('Service levels and terms')
                    ->schema([
                        Select::make('reporting_frequency')->options(ReportingFrequency::class)->default(ReportingFrequency::Monthly)->required(),
                        TextInput::make('response_hours')->label('Response within (hours)')->integer()->minValue(1)->maxValue(720),
                        TextInput::make('turnaround_days')->label('Turnaround (working days)')->integer()->minValue(1)->maxValue(365),
                        TextInput::make('revision_limit')->label('Revisions included per deliverable')->integer()->minValue(0)->maxValue(50),
                        Repeater::make('additional_charges')
                            ->label('Additional charges')
                            ->schema([
                                TextInput::make('description')->required()->maxLength(200),
                                TextInput::make('amount')->label('Amount, in the agreement\'s currency')->numeric()->minValue(0)->required(),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->maxItems(20)
                            ->addActionLabel('Add charge')
                            ->columnSpanFull(),
                        Textarea::make('exclusions')->rows(3)->maxLength(5000)->columnSpanFull(),
                        Textarea::make('notes')->rows(2)->maxLength(5000)->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Team')
                    ->schema([
                        Repeater::make('team')
                            ->hiddenLabel()
                            ->schema([
                                Select::make('user_id')->label('Member')->options(fn (): array => TeamMembers::options(Permission::ViewDelivery))->required()->searchable(),
                                TextInput::make('role')->maxLength(100)->placeholder('Designer, copywriter…'),
                                TextInput::make('hours_per_month')->label('Hours / month')->integer()->minValue(0)->maxValue(744),
                            ])
                            ->columns(3)
                            ->defaultItems(0)
                            ->maxItems(30)
                            ->addActionLabel('Add member'),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ServiceAgreementInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'service']))
            ->defaultSort('starts_on', 'desc')
            ->columns([
                TextColumn::make('workspace.name')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('service.name')->label('Service')->description(fn (ServiceAgreement $record): ?string => $record->package_name),
                TextColumn::make('status')->badge(),
                TextColumn::make('monthly_fee')->label('Monthly fee')->money(fn (ServiceAgreement $record): string => $record->currency)->placeholder('—')->sortable(),
                TextColumn::make('commitments')
                    ->label('Per month')
                    ->state(fn (ServiceAgreement $record): string => array_sum($record->committedQuantities()).' deliverables'),
                TextColumn::make('starts_on')->label('From')->date('d M Y')->sortable(),
                TextColumn::make('ends_on')->label('Until')->date('d M Y')->placeholder('Ongoing')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(AgreementStatus::class)->default(AgreementStatus::Active->value),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('service_id')->label('Service')->relationship('service', 'name'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            'deliverables' => DeliverablesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServiceAgreements::route('/'),
            'create' => CreateServiceAgreement::route('/create'),
            'view' => ViewServiceAgreement::route('/{record}'),
            'edit' => EditServiceAgreement::route('/{record}/edit'),
        ];
    }
}
