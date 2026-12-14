<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Workspaces\RelationManagers\DocumentsRelationManager;
use App\Models\ClientDocument;
use App\Models\ClientRequest;
use App\Models\Workspace;
use App\Services\Clients\ClientOnboarding;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The client portal home for an agency's client users: their workspace,
 * account manager, onboarding progress, brands, registered accounts and
 * the documents the agency shared with them. Leads, reports and requests
 * have their own pages, already limited to the client's workspaces.
 */
class ClientPortal extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.client-portal';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?int $navigationSort = -1;

    protected static ?string $navigationLabel = 'My account';

    protected static ?string $title = 'My account';

    protected static ?string $slug = 'portal';

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::UseClientPortal->value);
    }

    /**
     * The client's workspaces. A client user without assigned workspaces
     * sees none rather than everyone's.
     *
     * @return Collection<int, Workspace>
     */
    public function workspaces(): Collection
    {
        return Workspace::query()
            ->whereKey(TenantContext::workspaceIds() ?? [])
            ->where('status', 'active')
            ->with(['accountManager', 'brands', 'accounts' => fn ($query) => $query->orderBy('platform')])
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array{done: int, total: int}
     */
    public function onboarding(Workspace $workspace): array
    {
        return app(ClientOnboarding::class)->progress($workspace);
    }

    public function openRequests(): int
    {
        return ClientRequest::query()->open()->count();
    }

    public function requestsUrl(): string
    {
        return ClientRequestResource::getUrl('index');
    }

    public function newRequestUrl(): string
    {
        return ClientRequestResource::getUrl('create');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Shared documents')
            ->description('Proposals, agreements, reports and guidelines your agency shared with you.')
            ->query(fn (): Builder => ClientDocument::query()
                ->with('workspace')
                ->where('shared_with_client', true)
                ->whereIn('workspace_id', TenantContext::workspaceIds() ?? []))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('title')->searchable()->description(fn (ClientDocument $record): string => $record->file_name),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('workspace.name')->label('For')->visible(fn (): bool => count(TenantContext::workspaceIds() ?? []) > 1),
                TextColumn::make('status')->badge(),
                TextColumn::make('expires_on')->label('Valid until')->date('d M Y')->placeholder('—'),
                TextColumn::make('created_at')->label('Added')->date('d M Y'),
            ])
            ->recordActions([
                DocumentsRelationManager::downloadAction(),
            ])
            ->emptyStateHeading('No documents shared yet');
    }
}
