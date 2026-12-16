<?php

namespace App\Services\Ai;

use App\Enums\AiOutcome;
use App\Enums\Feature;
use App\Models\AiUsage;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\Entitlements;
use App\Services\Platform\UsageMeter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * The one way features ask for an AI draft. It decides whether the current
 * organization may use AI at all (this server set up for it, the plan
 * including it, the organization having switched it on, the month's
 * allowance not used up), sends only the prompt the feature built, and
 * records every request that reaches the service with its outcome and
 * tokens. A draft is never used as it comes: features save it for a member
 * to edit and approve.
 */
class AiAssistant
{
    public const string UsageMetric = 'ai_drafts';

    public function __construct(
        private TextGenerator $generator,
        private Entitlements $entitlements,
        private UsageMeter $usage,
        private AuditLogger $audit,
    ) {}

    /**
     * Why the organization cannot ask for a draft now, or null when it can.
     */
    public function unavailableReason(Organization $organization): ?string
    {
        if (! $this->generator->isConfigured()) {
            return 'AI drafting is not set up on this server.';
        }

        if (! $this->entitlements->allows(Feature::AiDrafting, $organization)) {
            return 'Your plan does not include AI drafting.';
        }

        if (! self::isSwitchedOnBy($organization)) {
            return 'AI drafting is switched off in organization settings.';
        }

        $allowance = $organization->plan->limit('ai_drafts_per_month');

        if ($allowance !== null && $this->usedThisMonth($organization) >= $allowance) {
            return 'This month\'s '.number_format($allowance).' AI drafts have been used.';
        }

        return null;
    }

    public function isAvailableTo(Organization $organization): bool
    {
        return $this->unavailableReason($organization) === null;
    }

    public function isConfigured(): bool
    {
        return $this->generator->isConfigured();
    }

    /**
     * Whether the organization has chosen to send data to the AI service.
     * Off until an owner switches it on.
     */
    public static function isSwitchedOnBy(Organization $organization): bool
    {
        return (bool) ($organization->settings['ai']['enabled'] ?? false);
    }

    public function usedThisMonth(Organization $organization): int
    {
        return $this->usage->current(self::UsageMetric, $organization->getKey());
    }

    /**
     * A draft for the given purpose about the given record. Counted against
     * the allowance before it is sent, so a failed request counts too.
     *
     * @throws AiDraftFailed
     */
    public function draft(string $purpose, AiPrompt $prompt, Model $subject, User $actor): string
    {
        $organization = TenantContext::organization();
        $reason = $organization === null ? 'AI drafting is not available here.' : $this->unavailableReason($organization);

        if ($reason !== null) {
            throw AiDraftFailed::notAvailable($reason);
        }

        $this->usage->increment(self::UsageMetric, 1, $organization->getKey());

        try {
            $reply = $this->generator->generate($prompt);
        } catch (AiDraftFailed $failure) {
            $this->record($purpose, $subject, $actor, $failure->outcome ?? AiOutcome::Failed, $failure->model, $failure->inputTokens, $failure->outputTokens, $failure->getMessage());

            throw $failure;
        }

        $usage = $this->record($purpose, $subject, $actor, AiOutcome::Succeeded, $reply->model, $reply->inputTokens, $reply->outputTokens);
        $this->audit->log('ai.drafted', 'AI draft requested', $subject, ['purpose' => $purpose, 'ai_usage_id' => $usage->getKey(), 'model' => $reply->model], $actor);

        return $reply->text;
    }

    private function record(string $purpose, Model $subject, User $actor, AiOutcome $outcome, ?string $model, int $inputTokens, int $outputTokens, ?string $error = null): AiUsage
    {
        return AiUsage::query()->create([
            'workspace_id' => $subject->getAttribute('workspace_id'),
            'user_id' => $actor->getKey(),
            'purpose' => $purpose,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'provider' => $this->generator->provider(),
            'model' => $model,
            'outcome' => $outcome,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'error' => $error === null ? null : mb_substr($error, 0, 300),
        ]);
    }
}
