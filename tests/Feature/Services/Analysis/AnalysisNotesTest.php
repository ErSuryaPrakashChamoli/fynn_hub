<?php

use App\Enums\AiOutcome;
use App\Enums\AnalysisKind;
use App\Enums\UserRole;
use App\Models\AiUsage;
use App\Models\AnalysisNote;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiReply;
use App\Services\Analysis\AnalysisFigures;
use App\Services\Analysis\AnalysisNotes;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00', 'Asia/Kolkata'));
    $this->member = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Finance']);
    $this->notes = app(AnalysisNotes::class);
});

/**
 * @param  list<array{heading: string, columns: list<string>, rows: list<list<string|int|float|null>>}>|null  $tables
 */
function campaignFigures(?Workspace $workspace, ?array $tables = null): AnalysisFigures
{
    return new AnalysisFigures(
        AnalysisKind::Ads,
        'Paid campaigns: Acme Finance',
        $workspace,
        null,
        $tables ?? [['heading' => 'Campaigns', 'columns' => ['Campaign', 'Leads'], 'rows' => [['Home loans', 12]]]],
        CarbonImmutable::parse('2026-12-01'),
        CarbonImmutable::parse('2026-12-10'),
    );
}

it('keeps the AI\'s draft unchecked, with the figures it was given', function () {
    $ai = aiAnswers(new AiReply('Home loans brought 12 leads.', 'claude-opus-5-5', 900, 300));
    switchOnAiAnalysis();

    $note = app(AnalysisNotes::class)->draft(campaignFigures($this->workspace), $this->member, '  Look at home loans  ');

    expect($note->fresh())
        ->kind->toBe(AnalysisKind::Ads)
        ->workspace_id->toBe($this->workspace->id)
        ->title->toBe('Paid campaigns: Acme Finance')
        ->body->toBe('Home loans brought 12 leads.')
        ->figures->toBe([['heading' => 'Campaigns', 'columns' => ['Campaign', 'Leads'], 'rows' => [['Home loans', 12]]]])
        ->periodLabel()->toBe('01 Dec 2026 – 10 Dec 2026')
        ->isChecked()->toBeFalse()
        ->created_by_user_id->toBe($this->member->id)
        ->and(AiUsage::query()->sole())->purpose->toBe('analysis.ads')->workspace_id->toBe($this->workspace->id)
        ->and($ai->prompts[0]->input)->toBe("About: Paid campaigns: Acme Finance\nClient: Acme Finance\nDays: 01 Dec 2026 to 10 Dec 2026\n\n<figures>\nCampaigns\nCampaign | Leads\nHome loans | 12\n</figures>\n\nThe team's guidance for this analysis: Look at home loans")
        ->and($ai->prompts[0]->instructions)->toContain('Use only the figures given.')->toContain('which campaigns bring leads')
        ->and($ai->prompts[0]->schema)->toBeNull();
});

it('keeps figures of every client as a note of no client', function () {
    aiAnswers(new AiReply('Leads rose.', 'claude-opus-5-5', 900, 300));
    switchOnAiAnalysis();

    $note = app(AnalysisNotes::class)->draft(campaignFigures(null), $this->member);

    expect($note->workspace_id)->toBeNull()
        ->and(AiUsage::query()->sole())->workspace_id->toBeNull()->subject_id->toBe($this->organization->id);
});

it('asks nothing when there are no figures, and keeps nothing when the AI fails', function () {
    $ai = aiAnswers(new AiDraftFailed('The AI service is busy. Try again in a minute.', AiOutcome::Busy));
    switchOnAiAnalysis();
    $notes = app(AnalysisNotes::class);

    expect(fn () => $notes->draft(campaignFigures($this->workspace, []), $this->member))->toThrow(ValidationException::class, 'There are no figures to analyse yet.')
        ->and($ai->prompts)->toBe([])
        ->and(fn () => $notes->draft(campaignFigures($this->workspace), $this->member))->toThrow(ValidationException::class, 'The AI service is busy. Try again in a minute.')
        ->and(AnalysisNote::query()->count())->toBe(0);
});

it('records who checked a note, and its words as they left them', function () {
    $note = AnalysisNote::factory()->create();

    $this->notes->check($note, '  Festive campaigns ', " Home loans brought 120 leads.\n", $this->member);

    expect($note->fresh())
        ->title->toBe('Festive campaigns')
        ->body->toBe('Home loans brought 120 leads.')
        ->isChecked()->toBeTrue()
        ->checked_by_user_id->toBe($this->member->id)
        ->and(AuditLog::query()->where('action', 'analysis_note.checked')->sole()->user_id)->toBe($this->member->id)
        ->and(fn () => $this->notes->check($note, 'Title', '  ', $this->member))->toThrow(ValidationException::class, 'Write the note, or delete it.');
});

it('deletes a note and records who did', function () {
    $note = AnalysisNote::factory()->checked()->create();

    $this->notes->delete($note, $this->member);

    expect(AnalysisNote::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'analysis_note.deleted')->sole())->user_id->toBe($this->member->id)->properties->toBe(['checked' => true]);
});
