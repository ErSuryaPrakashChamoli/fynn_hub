<?php

namespace App\Services\Reputation;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Sentiment;
use App\Models\Alert;
use App\Models\ReputationItem;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;

/**
 * Escalates review and mention responses that are past their due time.
 * One alert per organization lists them, critical while a negative one is
 * late. It is raised again only when another response becomes overdue, so
 * an hourly check does not repeat the same reminder every hour; it
 * resolves itself once no response is overdue.
 */
class ReputationMonitor
{
    public const AlertKey = 'reputation.responses_overdue';

    public function __construct(private AlertManager $alerts) {}

    /**
     * Checks the current organization and returns how many responses are
     * overdue.
     */
    public function run(): int
    {
        $overdue = ReputationItem::query()->overdue()->with('source')->orderBy('response_due_at')->get();

        if ($overdue->isEmpty()) {
            $this->alerts->resolve(self::AlertKey, 'No response overdue');

            return 0;
        }

        $alertedIds = array_map(intval(...), (array) data_get($this->openAlert()?->context, 'item_ids', []));

        if ($overdue->every(fn (ReputationItem $item): bool => in_array((int) $item->getKey(), $alertedIds, true))) {
            return $overdue->count();
        }

        $timezone = TenantContext::timezone();
        $negative = $overdue->contains(fn (ReputationItem $item): bool => $item->sentiment === Sentiment::Negative);
        $lines = $overdue->take(10)->map(fn (ReputationItem $item): string => ($item->author_name ?: 'Anonymous')
            .' on '.($item->source->name ?? 'an unknown source')
            .($item->rating === null ? '' : ", {$item->rating} stars")
            .', due '.$item->response_due_at->toImmutable()->setTimezone($timezone)->format('d M H:i'))->implode('; ');

        $this->alerts->raise(
            self::AlertKey,
            $negative ? AlertSeverity::Critical : AlertSeverity::Warning,
            "Review responses overdue: {$overdue->count()}".($negative ? ', including negative ones' : ''),
            $lines.($overdue->count() > 10 ? '; and '.($overdue->count() - 10).' more.' : '.').' Answer them under Reputation, or mark those that need no response.',
            context: ['item_ids' => $overdue->modelKeys()],
        );

        return $overdue->count();
    }

    private function openAlert(): ?Alert
    {
        return Alert::query()
            ->where('organization_id', TenantContext::id())
            ->where('key', self::AlertKey)
            ->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])
            ->latest('id')
            ->first();
    }
}
