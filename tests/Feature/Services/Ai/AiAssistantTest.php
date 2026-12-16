<?php

use App\Enums\AiOutcome;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Models\AiUsage;
use App\Models\AuditLog;
use App\Models\ReputationItem;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiPrompt;
use App\Services\Ai\AiReply;
use App\Services\Platform\UsageMeter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'UTC'));
    $this->member = User::factory()->role(UserRole::AccountManager)->create();
    $this->item = ReputationItem::factory()->create();
    $this->prompt = new AiPrompt('You write replies.', 'Rating: 2 out of 5');
});

it('says why AI drafting is unavailable until the server, the plan and the organization all allow it', function () {
    expect(app(AiAssistant::class)->unavailableReason($this->organization))->toBe('AI drafting is not set up on this server.');

    aiAnswers();
    $this->organization->update(['plan' => Plan::Trial]);

    expect(app(AiAssistant::class)->unavailableReason($this->organization->fresh()))->toBe('Your plan does not include AI drafting.');

    $this->organization->update(['plan' => Plan::Business]);

    expect(app(AiAssistant::class)->unavailableReason($this->organization->fresh()))->toBe('AI drafting is switched off in organization settings.');

    switchOnAiDrafting();

    expect(app(AiAssistant::class)->isAvailableTo($this->organization->fresh()))->toBeTrue();
});

it('records each request with the model and tokens, and counts it against the month', function () {
    $ai = aiAnswers(new AiReply('Thank you for your patience.', 'claude-opus-5-5', 640, 88));
    switchOnAiDrafting();

    expect(app(AiAssistant::class)->draft('reputation.reply', $this->prompt, $this->item, $this->member))->toBe('Thank you for your patience.')
        ->and($ai->prompts)->toBe([$this->prompt])
        ->and(AiUsage::query()->sole())->toMatchArray([
            'workspace_id' => $this->item->workspace_id,
            'user_id' => $this->member->id,
            'purpose' => 'reputation.reply',
            'subject_type' => $this->item->getMorphClass(),
            'subject_id' => $this->item->id,
            'provider' => 'fake',
            'model' => 'claude-opus-5-5',
            'outcome' => AiOutcome::Succeeded->value,
            'input_tokens' => 640,
            'output_tokens' => 88,
            'error' => null,
        ])
        ->and(app(AiAssistant::class)->usedThisMonth($this->organization))->toBe(1)
        ->and(AuditLog::query()->where('action', 'ai.drafted')->sole()->user_id)->toBe($this->member->id);
});

it('records a declined request with its tokens, counts it, and passes the reason on', function () {
    aiAnswers(new AiDraftFailed('The AI declined to draft this. Write it yourself.', AiOutcome::Refused, 'claude-opus-5-5', 700, 12));
    switchOnAiDrafting();

    expect(fn () => app(AiAssistant::class)->draft('reputation.reply', $this->prompt, $this->item, $this->member))
        ->toThrow(AiDraftFailed::class, 'The AI declined to draft this. Write it yourself.');

    expect(AiUsage::query()->sole())
        ->outcome->toBe(AiOutcome::Refused)
        ->input_tokens->toBe(700)
        ->output_tokens->toBe(12)
        ->error->toBe('The AI declined to draft this. Write it yourself.')
        ->and(app(AiAssistant::class)->usedThisMonth($this->organization))->toBe(1);
});

it('sends nothing once the month\'s allowance is used, until the next month', function () {
    $ai = aiAnswers(new AiReply('Thanks!', 'claude-opus-5-5', 500, 40));
    $this->organization->update(['plan' => Plan::Business]);
    switchOnAiDrafting();
    app(UsageMeter::class)->increment(AiAssistant::UsageMetric, 300, $this->organization->id);

    expect(fn () => app(AiAssistant::class)->draft('reputation.reply', $this->prompt, $this->item, $this->member))
        ->toThrow(AiDraftFailed::class, 'This month\'s 300 AI drafts have been used.');

    expect($ai->prompts)->toBe([])
        ->and(AiUsage::query()->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2027-01-01 00:30', 'UTC'));

    expect(app(AiAssistant::class)->draft('reputation.reply', $this->prompt, $this->item, $this->member))->toBe('Thanks!');
});

it('never sends a request while AI drafting is switched off', function () {
    $ai = aiAnswers(new AiReply('Thanks!', 'claude-opus-5-5', 500, 40));

    expect(fn () => app(AiAssistant::class)->draft('reputation.reply', $this->prompt, $this->item, $this->member))
        ->toThrow(AiDraftFailed::class, 'AI drafting is switched off in organization settings.');

    expect($ai->prompts)->toBe([])
        ->and(app(AiAssistant::class)->usedThisMonth($this->organization))->toBe(0);
});
