<?php

namespace App\Services\Delivery;

use App\Enums\AgreementStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableStatus;
use App\Models\Deliverable;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Turns an agreement's monthly commitments into planned deliverables. A
 * month is planned at most once per commitment: running it again only
 * tops up what is missing, and cancelled deliverables still count, so a
 * deliberate cancellation is not undone.
 */
class DeliveryPlanner
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @return int The number of deliverables created.
     */
    public function planMonth(ServiceAgreement $agreement, CarbonInterface $month, ?User $user = null): int
    {
        $month = CarbonImmutable::parse($month)->startOfMonth();

        return DB::transaction(function () use ($agreement, $month, $user): int {
            $agreement = ServiceAgreement::query()->with('service')->lockForUpdate()->findOrFail($agreement->getKey());

            if ($agreement->status !== AgreementStatus::Active || ! $agreement->coversMonth($month)) {
                return 0;
            }

            $dueOn = $agreement->ends_on !== null && $agreement->ends_on->lt($month->endOfMonth()) ? $agreement->ends_on : $month->endOfMonth();
            $created = 0;

            foreach ($agreement->committedQuantities() as $kind => $quantity) {
                $kindCase = DeliverableKind::tryFrom($kind) ?? DeliverableKind::Other;
                $existing = Deliverable::query()
                    ->where('service_agreement_id', $agreement->getKey())
                    ->where('kind', $kindCase)
                    ->whereDate('period_start', $month->toDateString())
                    ->count();

                for ($number = $existing + 1; $number <= $quantity; $number++) {
                    Deliverable::query()->create([
                        'workspace_id' => $agreement->workspace_id,
                        'service_agreement_id' => $agreement->getKey(),
                        'kind' => $kindCase,
                        'title' => "{$kindCase->getLabel()} {$number} of {$quantity} — {$month->format('M Y')}",
                        'period_start' => $month->toDateString(),
                        'due_on' => $dueOn->toDateString(),
                        'status' => DeliverableStatus::Planned,
                    ]);
                    $created++;
                }
            }

            if ($created > 0) {
                $this->audit->log('delivery.planned', "{$created} deliverables planned for {$month->format('M Y')}", $agreement, ['month' => $month->format('Y-m'), 'created' => $created], $user);
            }

            return $created;
        });
    }

    /**
     * Plan the month for every active agreement of the current organization.
     */
    public function planAll(CarbonInterface $month): int
    {
        $created = 0;

        ServiceAgreement::query()->activeIn($month)->orderBy('id')->each(function (ServiceAgreement $agreement) use ($month, &$created): void {
            $created += $this->planMonth($agreement, $month);
        });

        return $created;
    }
}
