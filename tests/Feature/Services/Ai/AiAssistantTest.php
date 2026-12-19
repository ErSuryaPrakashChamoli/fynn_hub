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

it('needs AI analysis switched on as well for anything but the drafting uses', function () {
    aiAnswers();
    switchOnAiDrafting();
    $assistant = app(AiAssistant::class);

    foreach (array_keys(AiUsage::Purposes) as $purpose) {
        $isDrafting = in_array($purpose, ['reputation.reply', 'content.copy', 'client_report.summary'], true);

        expect($assistant->unavailableReason($this->organization->fresh(), $purpose))->toBe($isDrafting ? null : 'AI ideas and analysis are switched off in organization settings.');
    }

    switchOnAiAnalysis();

    expect(array_filter(array_keys(AiUsage::Purposes), fn (string $purpose): bool => ! $assistant->isAvailableTo($this->organization->fresh(), $purpose)))->toBe([]);

    $this->organization->forceFill(['settings' => ['ai' => ['enabled' => false, 'analysis' => true]]])->save();

    expect($assistant->unavailableReason($this->organization->fresh(), 'analysis.ads'))->toBe('AI drafting is switched off in organization settings.')
        ->and(AiAssistant::analysisIsSwitchedOnBy($this->organization->fresh()))->toBeFalse();
});

it('sends nothing for analysis while only drafting is switched on', function () {
    $ai = aiAnswers(new AiReply('{"ideas":[]}', 'claude-opus-5-5', 500, 40));
    switchOnAiDrafting();

    expect(fn () => app(AiAssistant::class)->draftData('content.ideas', $this->prompt, $this->item, $this->member))
        ->toThrow(AiDraftFailed::class, 'AI ideas and analysis are switched off in organization settings.');

    expect($ai->prompts)->toBe([])
        ->and(AiUsage::query()->count())->toBe(0);
});

it('gives back data, and records an answer that is not data as unfinished', function () {
    aiAnswers(new AiReply('{"ideas":[{"title":"EMI explained"}]}', 'claude-opus-5-5', 500, 40), new AiReply('Here are some ideas', 'claude-opus-5-5', 510, 30));
    switchOnAiAnalysis();

    expect(app(AiAssistant::class)->draftData('content.ideas', $this->prompt, $this->item, $this->member))->toBe(['ideas' => [['title' => 'EMI explained']]])
        ->and(fn () => app(AiAssistant::class)->draftData('content.ideas', $this->prompt, $this->item, $this->member))->toThrow(AiDraftFailed::class, 'The AI did not finish its answer. Try again.')
        ->and(AiUsage::query()->orderBy('id')->get()->map(fn (AiUsage $usage): array => [$usage->outcome, $usage->input_tokens, $usage->output_tokens])->all())->toBe([
            [AiOutcome::Succeeded, 500, 40],
            [AiOutcome::Incomplete, 510, 30],
        ])
        ->and(AuditLog::query()->where('action', 'ai.drafted')->count())->toBe(1);
});

it('still counts as used once the month\'s allowance is gone', function () {
    aiAnswers();
    $this->organization->update(['plan' => Plan::Business]);
    switchOnAiAnalysis();
    app(UsageMeter::class)->increment(AiAssistant::UsageMetric, 300, $this->organization->id);

    expect(app(AiAssistant::class))
        ->isAvailableFor('report.question')->toBeFalse()
        ->isUsedFor('report.question')->toBeTrue();
});
