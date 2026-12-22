<?php

namespace App\Filament\Widgets;

use App\Enums\ClientDocumentStatus;
use App\Enums\Permission;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Deliverables\DeliverableResource;
use App\Filament\Resources\Prospects\ProspectResource;
use App\Models\ClientDocument;
use App\Models\ClientRequest;
use App\Models\Deliverable;
use App\Models\Prospect;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;

/**
 * What needs the agency's attention on the client side today: open,
 * overdue and escalated requests, overdue deliverables, contracts nearing
 * renewal and prospect follow-ups. Not affected by the dashboard filters.
 */
class ClientDeskOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 6;

    protected ?string $heading = 'Clients';

    protected ?string $description = 'Now. Not affected by the filters above.';

    protected ?string $pollingInterval = '120s';

    protected int|array|null $columns = ['md' => 2, 'xl' => 4];

    public static function canView(): bool
    {
        return Gate::allows(Permission::ViewClients->value);
    }

    protected function getStats(): array
    {
        $open = ClientRequest::query()->open();
        $renewals = ClientDocument::query()
            ->where('status', ClientDocumentStatus::Signed)
            ->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', today()->addDays((int) config('fynnhub.clients.renewal_notice_days')))
            ->count();

        $stats = [
            Stat::make('Open requests', (clone $open)->count())->icon(Heroicon::OutlinedLifebuoy)->url(ClientRequestResource::getUrl('index')),
            Stat::make('Overdue requests', (clone $open)->where('due_at', '<', now())->count())
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color((clone $open)->where('due_at', '<', now())->exists() ? 'danger' : null),
            Stat::make('First responses overdue', ClientRequest::query()->responseOverdue()->count())
                ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                ->description('Past the response time agreed with the client')
                ->color(ClientRequest::query()->responseOverdue()->exists() ? 'danger' : null),
            Stat::make('Escalated', (clone $open)->whereNotNull('escalated_at')->count())
                ->icon(Heroicon::OutlinedArrowTrendingUp)
                ->color((clone $open)->whereNotNull('escalated_at')->exists() ? 'danger' : null),
            Stat::make('Renewals due', $renewals)
                ->icon(Heroicon::OutlinedDocumentText)
                ->description('Signed documents expiring within '.config('fynnhub.clients.renewal_notice_days').' days')
                ->color($renewals > 0 ? 'warning' : null),
        ];

        if (DeliverableResource::canAccess()) {
            $overdue = Deliverable::query()->overdue()->count();
            $stats[] = Stat::make('Overdue deliverables', $overdue)
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->url(DeliverableResource::getUrl('index').'?'.http_build_query(['filters' => ['period' => ['value' => ''], 'overdue' => ['isActive' => true]]]))
                ->color($overdue > 0 ? 'danger' : null);
        }

        if (ProspectResource::canAccess()) {
            $stats[] = Stat::make('Follow-ups due', Prospect::query()->open()->where('next_follow_up_at', '<=', now())->count())
                ->icon(Heroicon::OutlinedPhoneArrowUpRight)
                ->url(ProspectResource::getUrl('index'));
        }

        return $stats;
    }
}
