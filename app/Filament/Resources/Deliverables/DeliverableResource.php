<?php

namespace App\Filament\Resources\Deliverables;

use App\Enums\DeliverableKind;
use App\Enums\DeliverableStatus;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Deliverables\Actions\DeliverableActions;
use App\Filament\Resources\Deliverables\Pages\CreateDeliverable;
use App\Filament\Resources\Deliverables\Pages\EditDeliverable;
use App\Filament\Resources\Deliverables\Pages\ListDeliverables;
use App\Filament\Resources\Deliverables\Pages\ViewDeliverable;
use App\Filament\Resources\Deliverables\Schemas\DeliverableInfolist;
use App\Filament\Support\Months;
use App\Filament\Support\TeamMembers;
use App\Models\Deliverable;
use App\Models\ServiceAgreement;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Every client's deliverables: planned from agreements or added by hand,
 * and moved through the workflow. Client users see their own workspaces'
 * work and approve it or ask for changes.
 */
class DeliverableResource extends Resource
{
    protected static ?string $model = Deliverable::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Clients';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Deliverables';

    protected static ?string $recordTitleAttribute = 'title';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::ServiceDelivery) && parent::canAccess();
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Auth::user()?->hasPermission(Permission::UseClientPortal)
            ? Deliverable::query()->where('status', DeliverableStatus::Completed)->count()
            : Deliverable::query()->overdue()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return Auth::user()?->hasPermission(Permission::UseClientPortal) ? 'Awaiting your approval' : 'Overdue';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return Auth::user()?->hasPermission(Permission::UseClientPortal) ? 'warning' : 'danger';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->required()
                    ->live()
                    ->disabledOn('edit'),
                Select::make('service_agreement_id')
                    ->label('Agreement')
                    ->options(fn (Get $get): array => ServiceAgreement::query()
                        ->with('service')
                        ->where('workspace_id', $get('workspace_id'))
                        ->get()
                        ->mapWithKeys(fn (ServiceAgreement $agreement): array => [$agreement->getKey() => $agreement->name])
                        ->all())
                    ->placeholder('Extra work, outside any agreement')
                    ->disabledOn('edit'),
                Select::make('kind')->options(DeliverableKind::class)->required()->searchable(),
                TextInput::make('title')->required()->maxLength(200),
                Select::make('period')
                    ->label('Month')
                    ->options(fn (): array => Months::options(3, 3))
                    ->default(now()->format('Y-m'))
                    ->required()
                    ->dehydrated()
                    ->visibleOn('create'),
                DatePicker::make('due_on')->label('Due on'),
                TextInput::make('estimated_hours')
                    ->label('Estimate (hours)')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(999)
                    ->helperText('For workload planning. Empty: the standard hours for its kind.'),
                Select::make('assigned_to_user_id')
                    ->label('Assign to')
                    ->options(fn (): array => TeamMembers::options(Permission::ViewDelivery))
                    ->searchable()
                    ->visibleOn('create'),
                Textarea::make('description')->rows(4)->maxLength(5000)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DeliverableInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'assignee', 'agreement.service']))
            ->defaultSort('due_on')
            ->columns([
                TextColumn::make('title')->searchable()->wrap()->description(fn (Deliverable $record): string => $record->kind->getLabel()),
                TextColumn::make('workspace.name')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->sortable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('—'),
                TextColumn::make('due_on')
                    ->label('Due')
                    ->date('d M Y')
                    ->sortable()
                    ->placeholder('—')
                    ->color(fn (Deliverable $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('revision_count')->label('Revisions')->numeric()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('period_start')->label('Month')->date('M Y')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('period')
                    ->label('Month')
                    ->options(fn (): array => Months::options())
                    ->default(now()->format('Y-m'))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereDate('period_start', Months::parse($data['value'])->toDateString())
                        : $query),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('status')->options(DeliverableStatus::class)->multiple(),
                SelectFilter::make('kind')->options(DeliverableKind::class)->multiple(),
                SelectFilter::make('assigned_to_user_id')
                    ->label('Assigned to')
                    ->options(fn (): array => TeamMembers::options(Permission::ViewDelivery))
                    ->visible(fn (): bool => Auth::user()?->hasPermission(Permission::ViewDelivery) === true),
                Filter::make('mine')
                    ->label('Assigned to me')
                    ->query(fn (Builder $query) => $query->where('assigned_to_user_id', Auth::id()))
                    ->visible(fn (): bool => Auth::user()?->hasPermission(Permission::ViewDelivery) === true),
                Filter::make('overdue')->query(fn (Builder $query) => $query->overdue()),
            ])
            ->recordActions([
                ViewAction::make(),
                ActionGroup::make(DeliverableActions::all()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeliverables::route('/'),
            'create' => CreateDeliverable::route('/create'),
            'view' => ViewDeliverable::route('/{record}'),
            'edit' => EditDeliverable::route('/{record}/edit'),
        ];
    }
}
