<?php

namespace App\Filament\Resources\Workspaces;

use App\Enums\Permission;
use App\Filament\Resources\Workspaces\Pages\EditWorkspace;
use App\Filament\Resources\Workspaces\Pages\ManageWorkspaces;
use App\Filament\Resources\Workspaces\Pages\ViewWorkspace;
use App\Filament\Resources\Workspaces\RelationManagers\AccountsRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\ActivitiesRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\AgreementsRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\BrandsRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\ContactsRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\ContentItemsRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\DeliverablesRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\OnboardingTasksRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\RequestsRelationManager;
use App\Filament\Resources\Workspaces\Schemas\WorkspaceInfolist;
use App\Filament\Support\TeamMembers;
use App\Models\Workspace;
use App\Rules\SafeOutboundUrl;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * An agency's clients, or a business's brands, with their profile,
 * contacts, brands, accounts, documents, requests, communications and
 * onboarding. Archived, never deleted: leads keep their workspace.
 * Members limited to some workspaces see only those.
 */
class WorkspaceResource extends Resource
{
    protected static ?string $model = Workspace::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Clients';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return Str::lower(TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'workspace');
    }

    public static function getNavigationLabel(): string
    {
        return Str::of(static::getModelLabel())->plural()->ucfirst()->toString();
    }

    /**
     * @return Builder<Workspace>
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $visible = TenantContext::workspaceIds();

        return $visible === null ? $query : $query->whereKey($visible);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('legal_name')->label('Legal name')->maxLength(255),
                TextInput::make('industry')->maxLength(100),
                TextInput::make('website_url')->label('Website')->url()->maxLength(255)->rule(new SafeOutboundUrl),
                TextInput::make('tax_id')->label('GSTIN / tax ID')->maxLength(30),
                Select::make('account_manager_user_id')
                    ->label('Account manager')
                    ->options(fn (): array => TeamMembers::options(Permission::ManageClients))
                    ->searchable(),
                DatePicker::make('client_since')->label('Client since')->maxDate(now()),
                Textarea::make('billing_address')->rows(2)->maxLength(1000)->columnSpanFull(),
                Textarea::make('notes')->rows(3)->maxLength(2000)->columnSpanFull(),
            ])
            ->columns(3);
    }

    public static function infolist(Schema $schema): Schema
    {
        return WorkspaceInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('accountManager')
                ->withCount(['leads', 'requests as open_requests_count' => fn (Builder $requests) => $requests->open()]))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->description(fn (Workspace $record): ?string => $record->legal_name),
                TextColumn::make('industry')->placeholder('—')->toggleable(),
                TextColumn::make('accountManager.name')->label('Account manager')->placeholder('—'),
                TextColumn::make('onboarding')
                    ->state(fn (Workspace $record): string => match (true) {
                        $record->onboarding_completed_at !== null => 'Onboarded',
                        $record->client_since !== null => 'Onboarding',
                        default => '—',
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Onboarded' => 'success',
                        'Onboarding' => 'warning',
                        default => 'gray',
                    }),
                IconColumn::make('is_default')->label('Default')->boolean()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->badge()->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('leads_count')->label('Leads')->numeric()->sortable(),
                TextColumn::make('open_requests_count')->label('Open requests')->numeric()->sortable(),
                TextColumn::make('slug')->color('gray')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(['active' => 'Active', 'archived' => 'Archived'])->default('active'),
                SelectFilter::make('account_manager_user_id')
                    ->label('Account manager')
                    ->options(fn (): array => TeamMembers::options(Permission::ManageClients)),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('archive')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Archived workspaces keep their leads and reports but receive no new members or sources.')
                    ->visible(fn (Workspace $record): bool => $record->isActive() && ! $record->is_default)
                    ->authorize('archive')
                    ->action(function (Workspace $record): void {
                        $record->update(['status' => 'archived']);
                        Notification::make()->title('Archived')->success()->send();
                    }),
                Action::make('restore')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (Workspace $record): bool => ! $record->isActive())
                    ->authorize('archive')
                    ->action(function (Workspace $record): void {
                        $record->update(['status' => 'active']);
                        Notification::make()->title('Restored')->success()->send();
                    }),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            'onboarding' => OnboardingTasksRelationManager::class,
            'contacts' => ContactsRelationManager::class,
            'brands' => BrandsRelationManager::class,
            'accounts' => AccountsRelationManager::class,
            'services' => AgreementsRelationManager::class,
            'deliverables' => DeliverablesRelationManager::class,
            'content' => ContentItemsRelationManager::class,
            'documents' => DocumentsRelationManager::class,
            'requests' => RequestsRelationManager::class,
            'communications' => ActivitiesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageWorkspaces::route('/'),
            'view' => ViewWorkspace::route('/{record}'),
            'edit' => EditWorkspace::route('/{record}/edit'),
        ];
    }
}
