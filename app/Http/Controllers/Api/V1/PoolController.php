<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PoolEntryStatus;
use App\Http\Controllers\Controller;
use App\Models\LeadPoolEntry;
use App\Services\Distribution\PoolClaimService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The distribution pools, for the LMS (contract L8). The LMS shows its
 * employees the open leads and forwards their claims here; FLI decides the
 * single winner, then asks the LMS to assign the lead (lead.assign).
 */
class PoolController extends Controller
{
    /**
     * GET /api/v1/pool?pool=open|odd_hour&limit=1-200: open, unexpired
     * entries of the leads that belong with the calling LMS, oldest first.
     */
    public function index(Request $request, PoolClaimService $claims): JsonResponse
    {
        $validated = $request->validate([
            'pool' => ['nullable', 'string', 'in:open,odd_hour'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $entries = LeadPoolEntry::query()
            ->where('status', PoolEntryStatus::Open)
            ->where('expires_at', '>', now())
            ->whereIn('lead_id', $claims->leadsOfCaller()->select('leads.id'))
            ->when($validated['pool'] ?? null, fn ($query, string $pool) => $query->where('pool', $pool))
            ->with(['lead.product', 'lead.source'])
            ->orderBy('opened_at')
            ->limit((int) ($validated['limit'] ?? 100))
            ->get();

        return response()->json([
            'data' => $entries->map(fn (LeadPoolEntry $entry): array => [
                'central_lead_id' => $entry->lead->central_lead_id,
                'reference' => $entry->lead->reference,
                'pool' => $entry->pool,
                'product' => $entry->lead->product?->code,
                'source' => $entry->lead->source?->code,
                'opened_at' => $entry->opened_at->toIso8601String(),
                'expires_at' => $entry->expires_at->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    /**
     * POST /api/v1/pool/claims {central_lead_id, lms_employee_id, name?}.
     * 200 when this claim won; 409 (or 404 for an unknown lead) with a
     * `reason_code` when it lost.
     */
    public function claim(Request $request, PoolClaimService $claims): JsonResponse
    {
        $validated = $request->validate([
            'central_lead_id' => ['required', 'string', 'size:26'],
            'lms_employee_id' => ['required', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:250'],
        ]);

        $result = $claims->claim($validated['central_lead_id'], $validated['lms_employee_id'], $validated['name'] ?? null);

        if ($result->won) {
            return response()->json([
                'success' => true,
                'claimed' => true,
                'decision_id' => (string) $result->decision?->getKey(),
                'message' => $result->message(),
            ]);
        }

        return response()->json([
            'success' => false,
            'claimed' => false,
            'reason_code' => $result->reason,
            'message' => $result->message(),
        ], $result->reason === 'not_found' ? 404 : 409);
    }
}
