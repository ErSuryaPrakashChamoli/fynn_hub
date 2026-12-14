<?php

use App\Enums\OperatingMode;
use App\Enums\Plan;
use App\Enums\ProspectLostReason;
use App\Enums\ProspectStage;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ClientActivity;
use App\Models\ClientContact;
use App\Models\ClientDocument;
use App\Models\Prospect;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ProspectPipeline;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->organization->update(['operating_mode' => OperatingMode::Agency]);
    $this->seller = User::factory()->role(UserRole::AccountManager)->create();
    $this->pipeline = app(ProspectPipeline::class);
});

it('turns a won prospect into a client with its contact, history and onboarding checklist', function () {
    $prospect = Prospect::factory()->stage(ProspectStage::Negotiation)->create([
        'company_name' => 'Acme Housing Finance',
        'contact_name' => 'Riya Sen',
        'contact_email' => 'riya@acme.test',
        'owner_user_id' => $this->seller->id,
    ]);
    $proposal = ClientDocument::factory()->create(['workspace_id' => null, 'prospect_id' => $prospect->id]);
    $call = ClientActivity::factory()->create(['prospect_id' => $prospect->id]);

    $workspace = $this->pipeline->win($prospect, $this->seller, ['legal_name' => 'Acme Housing Finance Ltd']);

    expect($workspace)
        ->name->toBe('Acme Housing Finance')
        ->legal_name->toBe('Acme Housing Finance Ltd')
        ->account_manager_user_id->toBe($this->seller->id)
        ->client_since->toDateString()->toBe(today()->toDateString())
        ->and(ClientContact::query()->where('workspace_id', $workspace->id)->sole())
        ->name->toBe('Riya Sen')
        ->email->toBe('riya@acme.test')
        ->is_primary->toBeTrue()
        ->and($proposal->fresh()->workspace_id)->toBe($workspace->id)
        ->and($call->fresh()->workspace_id)->toBe($workspace->id)
        ->and($workspace->onboardingTasks()->count())->toBe(count(config('fynnhub.clients.onboarding_checklist')))
        ->and($prospect->fresh())
        ->stage->toBe(ProspectStage::Won)
        ->workspace_id->toBe($workspace->id)
        ->won_at->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'prospect.won')->exists())->toBeTrue();
});

it('creates only one client when a prospect is won twice', function () {
    $prospect = Prospect::factory()->create();

    $this->pipeline->win($prospect, $this->seller);

    expect(fn () => $this->pipeline->win($prospect, $this->seller))->toThrow(ValidationException::class, 'already Won')
        ->and(Workspace::query()->where('is_default', false)->count())->toBe(1);
});

it('leaves the prospect open when the plan has no room for another client', function () {
    $this->organization->update(['plan' => Plan::Trial]);
    $prospect = Prospect::factory()->stage(ProspectStage::ProposalSent)->create(['contact_name' => 'Riya Sen']);

    expect(fn () => $this->pipeline->win($prospect, $this->seller))->toThrow(ValidationException::class, 'does not allow more workspaces')
        ->and($prospect->fresh()->stage)->toBe(ProspectStage::ProposalSent)
        ->and(ClientContact::query()->count())->toBe(0);
});

it('records why a prospect was lost and can bring it back into the pipeline', function () {
    $prospect = Prospect::factory()->create();

    $this->pipeline->lose($prospect, $this->seller, ProspectLostReason::Competitor, 'Signed with a bigger agency');

    expect($prospect->fresh())
        ->stage->toBe(ProspectStage::Lost)
        ->lost_reason->toBe(ProspectLostReason::Competitor)
        ->lost_note->toBe('Signed with a bigger agency');

    $this->pipeline->reopen($prospect, $this->seller);

    expect($prospect->fresh())
        ->stage->toBe(ProspectStage::Contacted)
        ->lost_reason->toBeNull();
});

it('only moves open prospects between open stages', function () {
    $prospect = Prospect::factory()->create();

    expect(fn () => $this->pipeline->moveTo($prospect, ProspectStage::Won, $this->seller))->toThrow(ValidationException::class);

    $this->pipeline->moveTo($prospect, ProspectStage::Qualified, $this->seller);
    expect($prospect->fresh()->stage)->toBe(ProspectStage::Qualified);

    $this->pipeline->win($prospect, $this->seller);

    expect(fn () => $this->pipeline->moveTo($prospect, ProspectStage::New, $this->seller))->toThrow(ValidationException::class)
        ->and(fn () => $this->pipeline->reopen($prospect, $this->seller))->toThrow(ValidationException::class, 'Only a lost prospect');
});
