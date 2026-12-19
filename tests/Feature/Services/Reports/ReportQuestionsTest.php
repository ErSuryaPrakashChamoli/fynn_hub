<?php

use App\Enums\AiOutcome;
use App\Enums\UserRole;
use App\Models\AiUsage;
use App\Models\User;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiReply;
use App\Services\Reports\ReportQuestions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 23:30', 'UTC'));
    $this->member = User::factory()->role(UserRole::Analyst)->create();
    $this->choices = [
        'sourceId' => [4 => 'Meta ads', 9 => "Walk-in\ndesk"],
        'productId' => [2 => 'Home loan'],
        'workspaceId' => [1 => 'Acme Finance'],
        'campaignId' => [],
        'channel' => ['facebook' => 'Facebook Lead Ads'],
        'team' => ['North' => 'North'],
    ];
    switchOnAiAnalysis();
});

/**
 * The AI's answer: leads by source over the last 30 days unless told
 * otherwise.
 *
 * @param  array<string, mixed>  $settings
 */
function questionReply(array $settings = []): AiReply
{
    return new AiReply(json_encode([
        'answerable' => true, 'why_not' => '', 'dimension' => 'source', 'second_dimension' => null, 'metrics' => ['leads'],
        'source_id' => null, 'product_id' => null, 'client_id' => null, 'campaign_id' => null, 'platform' => null, 'team' => null,
        'start_date' => null, 'end_date' => null, ...$settings,
    ]), 'claude-opus-5-5', 1200, 90);
}

/**
 * @return array<string, mixed>
 */
function askAboutLeads(string $question = 'Which source brought the most leads?'): array
{
    return app(ReportQuestions::class)->settings($question, test()->choices, test()->organization, test()->member);
}

it('turns a question into a report\'s settings, from the lists it was given', function () {
    $ai = aiAnswers(questionReply([
        'dimension' => 'Month', 'second_dimension' => 'team', 'metrics' => ['qualified_rate', 'Leads', 'profit'],
        'source_id' => 4, 'product_id' => 2, 'client_id' => 1, 'platform' => 'Facebook', 'team' => 'north',
        'start_date' => '2026-11-01', 'end_date' => '2026-11-30',
    ]));

    expect(askAboutLeads('  How did North do with home loans in November?  '))->toBe([
        'dimension' => 'month',
        'second_dimension' => 'team',
        'metrics' => ['leads', 'qualified_rate'],
        'filters' => ['sourceId' => 4, 'productId' => 2, 'workspaceId' => 1, 'channel' => 'facebook', 'team' => 'North'],
        'startDate' => '2026-11-01',
        'endDate' => '2026-11-30',
    ])
        ->and($ai->prompts[0]->input)
        ->toContain('Today: Tuesday 15 December 2026')
        ->toContain("Sources (source_id): \n- 4: Meta ads\n- 9: Walk-in desk")
        ->toContain('Campaigns (campaign_id): none')
        ->toContain("<question>\nHow did North do with home loans in November?\n</question>")
        ->and($ai->prompts[0]->instructions)->toContain('- qualified_rate: Qualified rate %')->toContain('- employee: Employee (LMS)')
        ->and(AiUsage::query()->sole())->purpose->toBe('report.question')->subject_id->toBe($this->organization->id);
});

it('keeps the organization\'s names out of the schema, which the AI service stores longer', function () {
    $ai = aiAnswers(questionReply());
    askAboutLeads();
    $schema = json_encode($ai->prompts[0]->schema);

    foreach (['Meta ads', 'Home loan', 'Acme', 'North'] as $name) {
        expect($schema)->not->toContain($name);
    }

    expect($ai->prompts[0]->schema['required'])->toBe(array_keys($ai->prompts[0]->schema['properties']));
});

it('covers the last 30 days without dates, and never a day to come', function (array $dates, string $from, string $until) {
    aiAnswers(questionReply($dates));

    expect(askAboutLeads())->startDate->toBe($from)->endDate->toBe($until);
})->with([
    'no dates' => [[], '2026-11-16', '2026-12-15'],
    'only an end' => [['end_date' => '2026-10-31'], '2026-10-02', '2026-10-31'],
    'only a start' => [['start_date' => '2026-12-01'], '2026-12-01', '2026-12-15'],
    'this month to its end' => [['start_date' => '2026-12-01', 'end_date' => '2026-12-31'], '2026-12-01', '2026-12-15'],
]);

it('drops a second grouping that adds nothing', function (string $first, string $second) {
    aiAnswers(questionReply(['dimension' => $first, 'second_dimension' => $second]));

    expect(askAboutLeads())->dimension->toBe($first)->second_dimension->toBeNull();
})->with([['source', 'source'], ['month', 'week']]);

it('stops instead of answering another question when a setting is not on the lists', function (array $settings) {
    aiAnswers(questionReply($settings));

    expect(fn () => askAboutLeads())->toThrow(ValidationException::class, 'The AI did not choose settings that fit your question.');
})->with([
    'unknown source' => [['source_id' => 77]],
    'unknown campaign' => [['campaign_id' => 1]],
    'unknown team' => [['team' => 'South']],
    'unknown platform' => [['platform' => 'instagram']],
    'unknown grouping' => [['dimension' => 'city']],
    'no known figure' => [['metrics' => ['profit']]],
    'impossible day' => [['start_date' => '2026-02-30']],
    'words for a day' => [['start_date' => 'last month']],
    'days to come' => [['start_date' => '2027-01-01', 'end_date' => '2027-01-31']],
    'the wrong way round' => [['start_date' => '2026-12-10', 'end_date' => '2026-12-01']],
]);

it('says why a report cannot answer, and passes a failure on', function () {
    aiAnswers(questionReply(['answerable' => false, 'why_not' => 'Reports do not show advertising costs.']), new AiDraftFailed('The AI service is busy. Try again in a minute.', AiOutcome::Busy), new AiReply('{}', 'claude-opus-5-5', 1, 1));

    expect(fn () => askAboutLeads())->toThrow(ValidationException::class, 'A report cannot answer this. Reports do not show advertising costs.')
        ->and(fn () => askAboutLeads())->toThrow(ValidationException::class, 'The AI service is busy. Try again in a minute.')
        ->and(fn () => askAboutLeads())->toThrow(ValidationException::class, 'A report cannot answer this.')
        ->and(fn () => askAboutLeads('   '))->toThrow(ValidationException::class, 'Write your question first.');
});
