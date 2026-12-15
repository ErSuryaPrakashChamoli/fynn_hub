<?php

namespace App\Filament\Pages;

use App\Enums\ContentStage;
use App\Enums\DeliverableStatus;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ContentItems\ContentItemResource;
use App\Filament\Resources\Deliverables\DeliverableResource;
use App\Filament\Resources\Workspaces\RelationManagers\DocumentsRelationManager;
use App\Models\ClientDocument;
use App\Models\ClientRequest;
use App\Models\ContentItem;
use App\Models\Workspace;
use App\Services\Clients\ClientOnboarding;
use App\Services\Delivery\DeliveryReport;
use App\Services\Platform\Entitlements;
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
 * account manager, onboarding progress, this month's deliverables, brands,
 * registered accounts and the documents the agency shared with them. Leads, reports and requests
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

    /**
     * This month's delivery figures, when the plan includes service delivery.
     *
     * @return array{committed: int, planned: int, in_progress: int, awaiting_approval: int, delivered: int, overdue: int, remaining: int}|null
     */
    public function delivery(Workspace $workspace): ?array
    {
        if (! app(Entitlements::class)->allows(Feature::ServiceDelivery)) {
            return null;
        }

        return app(DeliveryReport::class)->forClient($workspace, now());
    }

    /**
     * The deliverables waiting for the client's approval, for one workspace.
     */
    public function approvalsUrl(Workspace $workspace): string
    {
        return DeliverableResource::getUrl('index').'?'.http_build_query(['filters' => [
            'workspace_id' => ['value' => $workspace->getKey()],
            'status' => ['values' => [DeliverableStatus::Completed->value]],
        ]]);
    }

    /**
     * Content waiting for the client's decision, when the plan includes the
     * content studio.
     */
    public function contentAwaitingApproval(): ?int
    {
        if (! app(Entitlements::class)->allows(Feature::ContentStudio)) {
            return null;
        }

        return ContentItem::query()->where('stage', ContentStage::ClientReview)->count();
    }

    public function contentUrl(): string
    {
        return ContentItemResource::getUrl('index').'?'.http_build_query(['filters' => ['stage' => ['values' => [ContentStage::ClientReview->value]]]]);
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
                ->withUsableFile()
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
