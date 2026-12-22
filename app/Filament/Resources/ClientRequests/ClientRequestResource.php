<?php

namespace App\Filament\Resources\ClientRequests;

use App\Enums\Permission;
use App\Enums\RequestCategory;
use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Filament\Resources\ClientRequests\Pages\CreateClientRequest;
use App\Filament\Resources\ClientRequests\Pages\ListClientRequests;
use App\Filament\Resources\ClientRequests\Pages\ViewClientRequest;
use App\Filament\Resources\ClientRequests\RelationManagers\CommentsRelationManager;
use App\Filament\Resources\ClientRequests\Schemas\ClientRequestInfolist;
use App\Filament\Support\TeamMembers;
use App\Models\ClientRequest;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * The request desk. Client users raise requests and follow their own
 * workspaces' requests (the client portal); the agency team answers,
 * assigns and resolves them.
 */
class ClientRequestResource extends Resource
{
    protected static ?string $model = ClientRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static string|UnitEnum|null $navigationGroup = 'Clients';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Requests';

    protected static ?string $modelLabel = 'request';

    protected static ?string $recordTitleAttribute = 'subject';

    public static function getNavigationBadge(): ?string
    {
        $open = ClientRequest::query()->open()->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Open requests';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => self::workspaceOptions())
                    ->default(fn (): ?int => count(self::workspaceOptions()) === 1 ? array_key_first(self::workspaceOptions()) : null)
                    ->required(),
                Select::make('category')->options(RequestCategory::class)->default(RequestCategory::ChangeRequest)->required(),
                Select::make('priority')
                    ->options(RequestPriority::class)
                    ->default(RequestPriority::Normal)
                    ->required()
                    ->helperText('Urgent is for problems that stop work or affect live campaigns.'),
                TextInput::make('subject')->required()->maxLength(200)->columnSpanFull(),
                Textarea::make('description')->required()->rows(6)->maxLength(10_000)->columnSpanFull(),
            ])
            ->columns(3);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ClientRequestInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'assignee', 'raisedBy']))
            ->defaultSort('created_at', 'desc')
            ->poll('60s')
            ->columns([
                TextColumn::make('id')->label('Ref')->formatStateUsing(fn (ClientRequest $record): string => $record->reference())->sortable(),
                TextColumn::make('subject')->searchable()->wrap()->description(fn (ClientRequest $record): string => $record->category->getLabel()),
                TextColumn::make('workspace.name')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->visible(fn (): bool => count(self::workspaceOptions()) > 1),
                TextColumn::make('priority')->badge()->sortable(),
                TextColumn::make('status')->badge(),
                IconColumn::make('escalated_at')->label('Escalated')->boolean()
                    ->state(fn (ClientRequest $record): bool => $record->escalated_at !== null)
                    ->trueColor('danger')
                    ->falseIcon(Heroicon::OutlinedMinus)
                    ->falseColor('gray'),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('—'),
                TextColumn::make('due_at')
                    ->label('Due')
                    ->dateTime('d M Y, H:i')
                    ->sortable()
                    ->color(fn (ClientRequest $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('raisedBy.name')->label('Raised by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Raised')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(RequestStatus::class)
                    ->multiple()
                    ->default(array_map(fn (RequestStatus $status): string => $status->value, RequestStatus::open())),
                SelectFilter::make('priority')->options(RequestPriority::class)->multiple(),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => self::workspaceOptions()),
                SelectFilter::make('assigned_to_user_id')
                    ->label('Assigned to')
                    ->options(fn (): array => TeamMembers::options(Permission::ManageRequests))
                    ->visible(fn (): bool => Auth::user()?->hasPermission(Permission::ManageRequests) === true),
                Filter::make('mine')
                    ->label('Assigned to me')
                    ->query(fn (Builder $query) => $query->where('assigned_to_user_id', Auth::id()))
                    ->visible(fn (): bool => Auth::user()?->hasPermission(Permission::ManageRequests) === true),
                Filter::make('escalated')->query(fn (Builder $query) => $query->whereNotNull('escalated_at')),
                Filter::make('overdue')->query(fn (Builder $query) => $query->open()->where('due_at', '<', now())),
                Filter::make('response_overdue')->label('First response overdue')->query(fn (Builder $query) => $query->responseOverdue()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * The workspaces the current member may raise requests for: all active
     * ones, or only their own when limited to some.
     *
     * @return array<int, string>
     */
    public static function workspaceOptions(): array
    {
        $visible = TenantContext::workspaceIds();

        return Workspace::query()
            ->where('status', 'active')
            ->when($visible !== null, fn (Builder $query) => $query->whereKey($visible))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public static function getRelations(): array
    {
        return [
            'conversation' => CommentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClientRequests::route('/'),
            'create' => CreateClientRequest::route('/create'),
            'view' => ViewClientRequest::route('/{record}'),
        ];
    }
}
