<?php

namespace App\Services\Reports;

use App\Enums\Feature;
use App\Enums\MarketingMessageStatus;
use App\Enums\PublicationStatus;
use App\Enums\RequestStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\ClientRequest;
use App\Models\MarketingMessage;
use App\Models\Publication;
use App\Services\Ads\AdPerformanceReport;
use App\Services\Delivery\DeliveryReport;
use App\Services\Platform\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Every client (or brand) the member can see, side by side for a month:
 * leads and what the LMS made of them, ad spend and cost per lead and per
 * qualified lead (reached "qualified" in the LMS), work
 * delivered against what was promised, posts published, marketing
 * messages sent, and requests open now. Modules the plan does not include
 * are left out.
 */
class ClientOverviewReport
{
    public function __construct(
        private LeadReport $leads,
        private AdPerformanceReport $ads,
        private DeliveryReport $delivery,
        private Entitlements $entitlements,
    ) {}

    /**
     * The modules shown, as module => included in the plan.
     *
     * @return array{ads: bool, delivery: bool, social: bool, marketing: bool}
     */
    public function modules(): array
    {
        return [
            'ads' => $this->entitlements->allows(Feature::PaidAds),
            'delivery' => $this->entitlements->allows(Feature::ServiceDelivery),
            'social' => $this->entitlements->allows(Feature::SocialPublishing),
            'marketing' => $this->entitlements->allows(Feature::MarketingAutomation),
        ];
    }

    /**
     * @param  CarbonImmutable  $month  any day of the month, in the organization's timezone
     * @return Collection<int, array{workspace_id: int, workspace: string, received: int, delivered: int, approved: int, disbursed: int, spend: array<string, float>, cost_per_lead: array<string, ?float>, cost_per_qualified_lead: array<string, ?float>, committed: ?int, done: ?int, overdue: ?int, posts: ?int, messages: ?int, open_requests: int}>
     */
    public function rows(CarbonImmutable $month): Collection
    {
        $filters = new ReportFilters($month->startOfMonth(), $month->endOfMonth());
        $modules = $this->modules();
        $leads = $this->leads->byWorkspace($filters);
        $ads = $modules['ads'] ? $this->ads->campaigns($filters->from, $filters->until)->groupBy('workspace_id') : collect();
        $delivery = $modules['delivery'] ? $this->delivery->byClient($filters->from)->keyBy('workspace_id') : collect();
        $posts = $modules['social'] ? Publication::query()
            ->where('status', PublicationStatus::Published)
            ->whereBetween('published_at', $filters->between())
            ->selectRaw('workspace_id, COUNT(*) as total')
            ->groupBy('workspace_id')
            ->toBase()
            ->pluck('total', 'workspace_id') : collect();
        $messages = $modules['marketing'] ? MarketingMessage::query()
            ->where('status', MarketingMessageStatus::Sent)
            ->whereBetween('sent_at', $filters->between())
            ->selectRaw('workspace_id, COUNT(*) as total')
            ->groupBy('workspace_id')
            ->toBase()
            ->pluck('total', 'workspace_id') : collect();
        $requests = ClientRequest::query()
            ->whereIn('status', array_map(fn (RequestStatus $status): string => $status->value, array_filter(RequestStatus::cases(), fn (RequestStatus $status): bool => $status->isOpen())))
            ->selectRaw('workspace_id, COUNT(*) as total')
            ->groupBy('workspace_id')
            ->toBase()
            ->pluck('total', 'workspace_id');

        return collect(ClientRequestResource::workspaceOptions())
            ->map(function (string $name, int $id) use ($leads, $ads, $delivery, $posts, $messages, $requests, $modules): array {
                $stages = $leads->get($id, []);
                $spend = collect($ads->get($id, []))->groupBy('currency');

                return [
                    'workspace_id' => $id,
                    'workspace' => $name,
                    'received' => (int) ($stages['received'] ?? 0),
                    'delivered' => (int) ($stages['delivered'] ?? 0),
                    'approved' => (int) ($stages['approved'] ?? 0),
                    'disbursed' => (int) ($stages['disbursed'] ?? 0),
                    'spend' => $spend->map(fn (Collection $rows): float => round((float) $rows->sum('spend'), 2))->all(),
                    'cost_per_lead' => $spend->map(fn (Collection $rows): ?float => $rows->sum('leads') > 0 ? round((float) $rows->sum('spend') / $rows->sum('leads'), 2) : null)->all(),
                    'cost_per_qualified_lead' => $spend->map(fn (Collection $rows): ?float => $rows->sum('qualified') > 0 ? round((float) $rows->sum('spend') / $rows->sum('qualified'), 2) : null)->all(),
                    'committed' => $modules['delivery'] ? (int) ($delivery->get($id)['committed'] ?? 0) : null,
                    'done' => $modules['delivery'] ? (int) ($delivery->get($id)['delivered'] ?? 0) : null,
                    'overdue' => $modules['delivery'] ? (int) ($delivery->get($id)['overdue'] ?? 0) : null,
                    'posts' => $modules['social'] ? (int) $posts->get($id, 0) : null,
                    'messages' => $modules['marketing'] ? (int) $messages->get($id, 0) : null,
                    'open_requests' => (int) $requests->get($id, 0),
                ];
            })
            ->values();
    }
}
