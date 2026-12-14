<?php

namespace App\Console\Commands;

use App\Enums\ApiClientKind;
use App\Models\Lead;
use App\Services\Simulation\LocalApiSimulator;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('fynnhub:simulate-lms-events {lead : Central Lead ID or FH reference} {--scenario=disbursed : assigned, contacted, not_interested, approved or disbursed}')]
#[Description('SIMULATION: post LMS lifecycle events for a lead exactly as FYNN-ON would (not available in production)')]
class SimulateLmsEvents extends Command
{
    public function handle(LocalApiSimulator $simulator): int
    {
        if (app()->isProduction()) {
            $this->components->error('Simulations are disabled in production.');

            return self::FAILURE;
        }

        $lead = Lead::query()->with('lmsState')
            ->where('central_lead_id', $this->argument('lead'))
            ->orWhere('reference', $this->argument('lead'))
            ->first();

        if ($lead === null) {
            $this->components->error('Lead not found.');

            return self::FAILURE;
        }

        $steps = $this->steps((string) $this->option('scenario'));

        if ($steps === null) {
            $this->components->error('Unknown scenario.');

            return self::FAILURE;
        }

        $sequence = (int) ($lead->lmsState?->last_sequence ?? 0);
        $events = [];

        foreach ($steps as [$type, $data]) {
            $events[] = [
                'event_id' => 'sim_'.Str::ulid(),
                'event_type' => $type,
                'event_version' => 1,
                'occurred_at' => now()->toIso8601String(),
                'central_lead_id' => $lead->central_lead_id,
                'lms_record_type' => 'ai_customer_record',
                'lms_record_id' => $lead->lms_record_id ?? 'SIM-'.$lead->getKey(),
                'sequence' => ++$sequence,
                'data' => $data,
            ];
        }

        $result = TenantContext::run($lead->organization_id, fn (): array => $simulator->asTemporaryClient(ApiClientKind::Lms, null, fn ($credentials) => $simulator->send($credentials, 'POST', '/api/v1/lms/events', ['events' => $events])));

        $this->components->warn('SIMULATION: these events did not come from FYNN-ON.');
        $this->line('HTTP '.$result['status']);
        $this->line((string) json_encode($result['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $lead->refresh();
        $this->components->twoColumnDetail('Milestone', $lead->lms_milestone?->getLabel() ?? '-');
        $this->components->twoColumnDetail('Outcome', $lead->lms_outcome?->getLabel() ?? '-');

        return $result['status'] < 300 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<array{0: string, 1: array<string, mixed>}>|null
     */
    private function steps(string $scenario): ?array
    {
        $assigned = ['lead.assigned', [
            'lms_lead_id' => 'SIM-LD-'.random_int(1000, 9999),
            'assignee' => ['lms_employee_id' => 'SIM-E1', 'name' => 'Simulated Caller', 'designation' => 'Caller'],
            'manager' => ['lms_employee_id' => 'SIM-E2', 'name' => 'Simulated Manager', 'designation' => 'Manager'],
            'team_leader' => ['lms_employee_id' => 'SIM-E3', 'name' => 'Simulated Team Leader', 'designation' => 'Team Leader'],
            'caller' => ['lms_employee_id' => 'SIM-E1', 'name' => 'Simulated Caller', 'designation' => 'Caller'],
        ]];
        $contacted = ['lead.follow_up_recorded', ['follow_up_status' => 'Interested']];
        $application = ['application.stage_changed', ['application_id' => 'SIM-APP-'.random_int(1000, 9999), 'field' => 'journey_status', 'value' => 'underwriting']];
        $approved = ['application.stage_changed', ['field' => 'journey_status', 'value' => 'sanctioned', 'amount' => 500000, 'lender' => 'Simulated Bank']];
        $disbursed = ['application.disbursed', ['amount' => 495000, 'lender' => 'Simulated Bank', 'disbursed_at' => now()->toIso8601String()]];

        return match ($scenario) {
            'assigned' => [$assigned],
            'contacted' => [$assigned, $contacted],
            'not_interested' => [$assigned, ['lead.follow_up_recorded', ['follow_up_status' => 'Not Interested']]],
            'approved' => [$assigned, $contacted, $application, $approved],
            'disbursed' => [$assigned, $contacted, $application, $approved, $disbursed],
            default => null,
        };
    }
}
