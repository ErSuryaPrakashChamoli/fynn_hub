<?php

namespace App\Services\Clients;

use App\Enums\ProspectLostReason;
use App\Enums\ProspectStage;
use App\Models\ClientActivity;
use App\Models\ClientContact;
use App\Models\ClientDocument;
use App\Models\Proposal;
use App\Models\Prospect;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\WorkspaceManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves prospects through the agency's sales pipeline. Winning a prospect
 * turns it into a client: a workspace with the prospect's contact as its
 * primary contact, its proposals and history, and an onboarding checklist.
 */
class ProspectPipeline
{
    public function __construct(
        private WorkspaceManager $workspaces,
        private ClientOnboarding $onboarding,
        private AuditLogger $audit,
    ) {}

    public function moveTo(Prospect $prospect, ProspectStage $stage, User $user): Prospect
    {
        if (! $stage->isOpen()) {
            throw ValidationException::withMessages(['stage' => 'Use "Won" or "Lost" to close a prospect.']);
        }

        return DB::transaction(function () use ($prospect, $stage, $user): Prospect {
            $locked = $this->lockOpen($prospect);

            if ($locked->stage === $stage) {
                return $locked;
            }

            $from = $locked->stage;
            $locked->forceFill(['stage' => $stage, 'stage_changed_at' => now()])->save();
            $this->audit->log('prospect.stage_changed', "Prospect {$locked->company_name} moved to {$stage->getLabel()}", $locked, ['from' => $from->value, 'to' => $stage->value], $user);

            return $locked;
        });
    }

    /**
     * Sign the prospect as a client.
     *
     * @param  array{name?: ?string, legal_name?: ?string, industry?: ?string, website_url?: ?string, account_manager_user_id?: ?int}  $client
     */
    public function win(Prospect $prospect, User $user, array $client = []): Workspace
    {
        return DB::transaction(function () use ($prospect, $user, $client): Workspace {
            $locked = $this->lockOpen($prospect);

            $workspace = $this->workspaces->create($locked->organization, array_filter([
                'name' => filled($client['name'] ?? null) ? $client['name'] : $locked->company_name,
                'industry' => $client['industry'] ?? $locked->industry,
                'website_url' => $client['website_url'] ?? $locked->website_url,
            ], filled(...)));

            $workspace->forceFill([
                'legal_name' => $client['legal_name'] ?? null,
                'account_manager_user_id' => $client['account_manager_user_id'] ?? $locked->owner_user_id,
                'client_since' => today(),
            ])->save();

            if (filled($locked->contact_name)) {
                ClientContact::query()->create([
                    'workspace_id' => $workspace->getKey(),
                    'name' => $locked->contact_name,
                    'designation' => $locked->contact_designation,
                    'email' => $locked->contact_email,
                    'phone' => $locked->contact_phone,
                    'is_primary' => true,
                    'receives_reports' => true,
                ]);
            }

            ClientDocument::query()->where('prospect_id', $locked->getKey())->update(['workspace_id' => $workspace->getKey()]);
            ClientActivity::query()->where('prospect_id', $locked->getKey())->update(['workspace_id' => $workspace->getKey()]);
            Proposal::query()->where('prospect_id', $locked->getKey())->update(['workspace_id' => $workspace->getKey()]);

            $this->onboarding->start($workspace);

            $locked->forceFill([
                'stage' => ProspectStage::Won,
                'stage_changed_at' => now(),
                'won_at' => now(),
                'next_follow_up_at' => null,
                'workspace_id' => $workspace->getKey(),
            ])->save();

            $this->audit->log('prospect.won', "Prospect {$locked->company_name} won and added as a client", $locked, ['workspace_id' => $workspace->getKey()], $user);

            return $workspace;
        });
    }

    public function lose(Prospect $prospect, User $user, ProspectLostReason $reason, ?string $note = null): void
    {
        DB::transaction(function () use ($prospect, $user, $reason, $note): void {
            $locked = $this->lockOpen($prospect);

            $locked->forceFill([
                'stage' => ProspectStage::Lost,
                'stage_changed_at' => now(),
                'lost_at' => now(),
                'lost_reason' => $reason,
                'lost_note' => filled($note) ? $note : null,
                'next_follow_up_at' => null,
            ])->save();

            $this->audit->log('prospect.lost', "Prospect {$locked->company_name} lost: {$reason->getLabel()}", $locked, array_filter(['reason' => $reason->value, 'note' => $note]), $user);
        });
    }

    /**
     * Bring a lost prospect back into the pipeline. A won prospect is a
     * client and cannot be reopened.
     */
    public function reopen(Prospect $prospect, User $user): void
    {
        DB::transaction(function () use ($prospect, $user): void {
            $locked = Prospect::query()->lockForUpdate()->findOrFail($prospect->getKey());

            if ($locked->stage !== ProspectStage::Lost) {
                throw ValidationException::withMessages(['stage' => 'Only a lost prospect can be reopened.']);
            }

            $locked->forceFill([
                'stage' => ProspectStage::Contacted,
                'stage_changed_at' => now(),
                'lost_at' => null,
                'lost_reason' => null,
                'lost_note' => null,
            ])->save();

            $this->audit->log('prospect.reopened', "Prospect {$locked->company_name} reopened", $locked, user: $user);
        });
    }

    /**
     * Reload the prospect under a row lock and refuse a closed one, so two
     * people winning it at once cannot create two clients.
     */
    private function lockOpen(Prospect $prospect): Prospect
    {
        $locked = Prospect::query()->lockForUpdate()->findOrFail($prospect->getKey());

        if (! $locked->stage->isOpen()) {
            throw ValidationException::withMessages(['stage' => "This prospect is already {$locked->stage->getLabel()}."]);
        }

        return $locked;
    }
}
