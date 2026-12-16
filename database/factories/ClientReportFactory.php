<?php

namespace Database\Factories;

use App\Enums\ClientReportStatus;
use App\Models\ClientReport;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientReport>
 */
class ClientReportFactory extends Factory
{
    /**
     * A draft for November 2026 with leads and ad spend, and October's
     * figures beside them.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $row = fn (int $received, int $delivered, int $approved, int $disbursed, float $spend): array => [
            'received' => $received, 'delivered' => $delivered, 'approved' => $approved, 'disbursed' => $disbursed,
            'spend' => ['INR' => $spend], 'cost_per_lead' => ['INR' => round($spend / max($received, 1), 2)],
            'committed' => null, 'done' => null, 'overdue' => null, 'posts' => null, 'messages' => null, 'open_requests' => 2,
        ];

        return [
            'workspace_id' => Workspace::factory(),
            'month' => '2026-11-01',
            'status' => ClientReportStatus::Draft,
            'figures' => [
                'modules' => ['ads' => true, 'delivery' => false, 'social' => false, 'marketing' => false],
                'current' => $row(120, 110, 30, 12, 45_000.0),
                'previous' => $row(95, 90, 22, 9, 40_000.0),
            ],
            'figures_at' => now(),
            'prepared_by_user_id' => User::factory(),
        ];
    }

    public function published(): static
    {
        return $this->state(fn (): array => [
            'status' => ClientReportStatus::Published,
            'summary' => 'Leads rose to 120 from 95 in October.',
            'published_by_user_id' => User::factory(),
            'published_at' => now(),
        ]);
    }
}
