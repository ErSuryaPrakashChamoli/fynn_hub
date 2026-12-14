<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadUpdate;
use App\Services\Leads\LeadStatusPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lead status for the systems that sent the leads. A client sees only leads
 * that include a submission from its own source.
 */
class LeadController extends Controller
{
    public function __construct(private LeadStatusPresenter $presenter) {}

    /**
     * GET /api/v1/leads/{id}: by Central Lead ID or FynnHub reference.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $lead = $this->visibleLeads($request)
            ->where(fn (Builder $query) => $query->where('central_lead_id', $id)->orWhere('reference', $id))
            ->first();

        return $lead === null
            ? $this->notFound()
            : response()->json(['data' => $this->presenter->present($lead)]);
    }

    /**
     * GET /api/v1/leads/lookup?external_id=...: by the source's own ID (for
     * the website: its `fynnedge:{source}:{id}` reference).
     */
    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate(['external_id' => ['required', 'string', 'max:191']]);
        $source = $this->clientSource($request);

        $lead = $this->visibleLeads($request)
            ->whereHas('submissions', fn (Builder $query) => $query
                ->where('external_id', $validated['external_id'])
                ->where('lead_source_id', $source?->getKey()))
            ->first();

        return $lead === null
            ? $this->notFound()
            : response()->json(['data' => $this->presenter->present($lead)]);
    }

    /**
     * GET /api/v1/leads/changes?after=<cursor>&limit=<1-500>: the changes
     * feed. Pass the returned `next_cursor` as `after` next time.
     */
    public function changes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'after' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $after = (int) ($validated['after'] ?? 0);
        $limit = (int) ($validated['limit'] ?? 100);
        $sourceId = $this->clientSource($request)?->getKey();

        $updates = LeadUpdate::query()
            ->where('id', '>', $after)
            ->whereHas('lead.submissions', fn (Builder $query) => $query->where('lead_source_id', $sourceId))
            ->with(['lead.product', 'lead.source', 'lead.lmsState'])
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $updates->count() > $limit;
        $page = $updates->take($limit);

        return response()->json([
            'data' => $page->map(fn (LeadUpdate $update): array => [
                'cursor' => $update->getKey(),
                'type' => $update->type,
                'changed_at' => $update->created_at?->toIso8601String(),
                'lead' => $this->presenter->present($update->lead, withHistory: false),
            ])->values()->all(),
            'next_cursor' => $page->last()?->getKey() ?? $after,
            'has_more' => $hasMore,
        ]);
    }

    /**
     * @return Builder<Lead>
     */
    private function visibleLeads(Request $request): Builder
    {
        $sourceId = $this->clientSource($request)?->getKey();

        return Lead::query()->whereHas('submissions', fn (Builder $query) => $query->where('lead_source_id', $sourceId));
    }

    private function clientSource(Request $request): ?LeadSource
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');

        return $client->source ?? ($client->kind->value === 'website' ? LeadSource::findByCode(LeadSource::Website) : null);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Lead not found.'], 404);
    }
}
