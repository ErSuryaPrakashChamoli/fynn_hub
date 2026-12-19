<?php

namespace App\Services\Ai;

use App\Enums\AiOutcome;
use App\Enums\Feature;
use App\Models\AiUsage;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\Entitlements;
use App\Services\Platform\UsageMeter;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * The one way features ask for an AI draft. It decides whether the current
 * organization may use AI at all (this server set up for it, the plan
 * including it, the organization having switched it on, the month's
 * allowance not used up), sends only the prompt the feature built, and
 * records every request that reaches the service with its outcome and
 * tokens. Ideas, analysis and questions send other data than drafting
 * does, so an owner switches them on separately. A draft is never used as
 * it comes: a member edits and approves it, or checks what it chose.
 */
class AiAssistant
{
    public const string UsageMetric = 'ai_drafts';

    /**
     * The uses an owner allows by switching on AI drafting. Every other
     * purpose needs AI analysis switched on as well.
     *
     * @var list<string>
     */
    public const array DraftingPurposes = ['reputation.reply', 'content.copy', 'client_report.summary'];

    public function __construct(
        private TextGenerator $generator,
        private Entitlements $entitlements,
        private UsageMeter $usage,
        private AuditLogger $audit,
    ) {}

    /**
     * Why the organization cannot ask for a draft for a purpose now, or
     * null when it can.
     */
    public function unavailableReason(Organization $organization, string $purpose = self::DraftingPurposes[0]): ?string
    {
        $reason = $this->notAllowedReason($organization, $purpose);

        if ($reason !== null) {
            return $reason;
        }

        $allowance = $organization->plan->limit('ai_drafts_per_month');

        if ($allowance !== null && $this->usedThisMonth($organization) >= $allowance) {
            return 'This month\'s '.number_format($allowance).' AI drafts have been used.';
        }

        return null;
    }

    private function notAllowedReason(Organization $organization, string $purpose): ?string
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

        if (! in_array($purpose, self::DraftingPurposes, true) && ! self::analysisIsSwitchedOnBy($organization)) {
            return 'AI ideas and analysis are switched off in organization settings.';
        }

        return null;
    }

    public function isAvailableTo(Organization $organization, string $purpose = self::DraftingPurposes[0]): bool
    {
        return $this->unavailableReason($organization, $purpose) === null;
    }

    /**
     * Whether the current organization uses AI for a purpose, whatever is
     * left of the month's allowance.
     */
    public function isUsedFor(string $purpose): bool
    {
        $organization = TenantContext::organization();

        return $organization !== null && $this->notAllowedReason($organization, $purpose) === null;
    }

    /**
     * Whether a purpose can be used in the current organization now.
     */
    public function isAvailableFor(string $purpose): bool
    {
        $organization = TenantContext::organization();

        return $organization !== null && $this->isAvailableTo($organization, $purpose);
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

    /**
     * Whether the organization has also chosen to send it marketing figures
     * and questions, for ideas and analysis. Off until an owner switches it
     * on, and off whenever AI drafting is.
     */
    public static function analysisIsSwitchedOnBy(Organization $organization): bool
    {
        return self::isSwitchedOnBy($organization) && ($organization->settings['ai']['analysis'] ?? false);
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
        return $this->ask($purpose, $prompt, $subject, $actor, fn (AiReply $reply): string => $reply->text);
    }

    /**
     * An answer in the shape of the prompt's schema. An answer that is not
     * is refused, and recorded as unfinished.
     *
     * @return array<string, mixed>
     *
     * @throws AiDraftFailed
     */
    public function draftData(string $purpose, AiPrompt $prompt, Model $subject, User $actor): array
    {
        return $this->ask($purpose, $prompt, $subject, $actor, function (AiReply $reply): array {
            $data = json_decode($reply->text, true);

            return is_array($data) ? $data : throw new AiDraftFailed('The AI did not finish its answer. Try again.', AiOutcome::Incomplete, $reply->model, $reply->inputTokens, $reply->outputTokens);
        });
    }

    /**
     * @template TAnswer
     *
     * @param  Closure(AiReply): TAnswer  $read  the answer taken from the reply, or AiDraftFailed when it cannot be used
     * @return TAnswer
     *
     * @throws AiDraftFailed
     */
    private function ask(string $purpose, AiPrompt $prompt, Model $subject, User $actor, Closure $read): mixed
    {
        $organization = TenantContext::organization();
        $reason = $organization === null ? 'AI drafting is not available here.' : $this->unavailableReason($organization, $purpose);

        if ($reason !== null) {
            throw AiDraftFailed::notAvailable($reason);
        }

        $this->usage->increment(self::UsageMetric, 1, $organization->getKey());

        try {
            $reply = $this->generator->generate($prompt);
            $answer = $read($reply);
        } catch (AiDraftFailed $failure) {
            $this->record($purpose, $subject, $actor, $failure->outcome ?? AiOutcome::Failed, $failure->model, $failure->inputTokens, $failure->outputTokens, $failure->getMessage());

            throw $failure;
        }

        $usage = $this->record($purpose, $subject, $actor, AiOutcome::Succeeded, $reply->model, $reply->inputTokens, $reply->outputTokens);
        $this->audit->log('ai.drafted', 'AI draft requested', $subject, ['purpose' => $purpose, 'ai_usage_id' => $usage->getKey(), 'model' => $reply->model], $actor);

        return $answer;
    }

    private function record(string $purpose, Model $subject, User $actor, AiOutcome $outcome, ?string $model, int $inputTokens, int $outputTokens, ?string $error = null): AiUsage
    {
        return AiUsage::query()->create([
            'workspace_id' => $subject instanceof Workspace ? $subject->getKey() : $subject->getAttribute('workspace_id'),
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
