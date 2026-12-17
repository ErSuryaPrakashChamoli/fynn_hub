<?php

use App\Enums\AiOutcome;
use App\Enums\ReputationKind;
use App\Enums\ReputationPlatform;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\Membership;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiReply;
use App\Services\Reputation\Reputation;
use App\Services\Reputation\ReputationImporter;
use App\Services\Reputation\ReputationReport;
use App\Services\Reputation\SentimentEstimator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->reputation = app(Reputation::class);
    $this->source = ReputationSource::factory()->create(['name' => 'Acme Pune']);
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
});

it('estimates the sentiment of words, turning around negated ones', function (string $text, Sentiment $expected) {
    expect(app(SentimentEstimator::class)->estimate($text)['sentiment'])->toBe($expected);
})->with([
    'praise' => ['Very helpful staff, quick disbursal. Highly recommend!', Sentiment::Positive],
    'complaint' => ['Worst experience, hidden charges and rude agents', Sentiment::Negative],
    'negated praise' => ['The service was not good and not helpful', Sentiment::Negative],
    'negated complaint' => ['No issues at all, never disappointed', Sentiment::Positive],
    'Hinglish' => ['Bakwas service, bilkul bekar', Sentiment::Negative],
    'plain' => ['I applied for a home loan last month', Sentiment::Neutral],
]);

it('records a rated review with a response due within a day when negative', function () {
    $item = $this->reputation->record($this->source, ['rating' => '2', 'body' => 'Nobody called back', 'author_name' => 'Ravi K', 'published_at' => '2026-12-14 18:00'], $this->manager);

    expect($item)
        ->kind->toBe(ReputationKind::Review)
        ->sentiment->toBe(Sentiment::Negative)
        ->sentiment_source->toBe(ReputationItem::SentimentFromRating)
        ->status->toBe(ReputationStatus::New)
        ->response_due_at->toDateTimeString()->toBe(now()->addDay()->toDateTimeString())
        ->workspace_id->toBe($this->source->workspace_id);

    $positive = $this->reputation->record($this->source, ['rating' => 5, 'body' => 'Bad start but they fixed everything']);

    expect($positive->sentiment)->toBe(Sentiment::Positive)
        ->and($positive->response_due_at->toDateTimeString())->toBe(now()->addHours(72)->toDateTimeString());
});

it('needs no response to mentions unless they are negative', function () {
    $mentions = ReputationSource::factory()->create(['platform' => ReputationPlatform::X, 'name' => 'X search']);

    $praise = $this->reputation->record($mentions, ['body' => 'Great experience with @acme, super quick']);
    $complaint = $this->reputation->record($mentions, ['body' => 'Acme agents keep harassing me, total fraud']);

    expect($praise)->kind->toBe(ReputationKind::Mention)->status->toBe(ReputationStatus::NotNeeded)->sentiment_source->toBe(ReputationItem::SentimentFromWords)
        ->and($complaint)->status->toBe(ReputationStatus::New)->sentiment->toBe(Sentiment::Negative);
});

it('skips an item already recorded from the source', function () {
    expect($this->reputation->record($this->source, ['external_id' => 'g-1', 'rating' => 4, 'body' => 'Fine']))->not->toBeNull()
        ->and($this->reputation->record($this->source, ['external_id' => 'g-1', 'rating' => 5, 'body' => 'Edited later']))->toBeNull()
        ->and($this->reputation->record($this->source, ['author_name' => 'Asha', 'body' => 'Quick  service', 'published_at' => '2026-12-10 09:00']))->not->toBeNull()
        ->and($this->reputation->record($this->source, ['author_name' => 'ASHA', 'body' => 'quick service', 'published_at' => '2026-12-10 17:00']))->toBeNull()
        ->and($this->reputation->record(ReputationSource::factory()->create(), ['external_id' => 'g-1', 'rating' => 4, 'body' => 'Fine']))->not->toBeNull();
});

it('refuses items it cannot record', function (array $data, string $field) {
    expect(fn () => $this->reputation->record($this->source, $data))->toThrow(function (ValidationException $exception) use ($field): void {
        expect($exception->errors())->toHaveKey($field);
    });
})->with([
    'nothing said' => [['body' => '  '], 'body'],
    'six stars' => [['rating' => 6, 'body' => 'Wow'], 'rating'],
    'half a star' => [['rating' => '3.5', 'body' => 'Hmm'], 'rating'],
    'from the future' => [['body' => 'Later', 'published_at' => '2026-12-16 10:00'], 'published_at'],
    'not a link' => [['body' => 'Text', 'url' => 'javascript:alert(1)'], 'url'],
]);

it('drafts, approves and records the reply as posted', function () {
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id]);
    $writer = User::factory()->role(UserRole::Admin)->create();

    $this->reputation->draftReply($item, 'Sorry, Ravi. Our branch manager will call you today.', $writer);

    expect($item->status)->toBe(ReputationStatus::Drafted)
        ->and(fn () => $this->reputation->markResponded($item, null, '2026-12-15 10:00', $writer))->toThrow(ValidationException::class);

    $this->reputation->approveReply($item, $this->manager);

    expect(fn () => $this->reputation->markResponded($item, null, '2026-12-15 12:00', $writer))->toThrow(ValidationException::class, 'future');

    $this->reputation->markResponded($item, null, '2026-12-15 10:30', $writer);

    expect($item->fresh())
        ->status->toBe(ReputationStatus::Responded)
        ->reply->toBe('Sorry, Ravi. Our branch manager will call you today.')
        ->approved_by_user_id->toBe($this->manager->id)
        ->responded_by_user_id->toBe($writer->id)
        ->and($item->fresh()->responded_at->equalTo(CarbonImmutable::parse('2026-12-15 10:30', 'Asia/Kolkata')))->toBeTrue();
});

it('suggests a reply as a draft that a member edits and approves, sending only the review and the client\'s name', function () {
    $ai = aiAnswers(new AiReply('"Sorry for the wait, Ravi. Please call our helpline 1800 123 4567 and we will sort it out today."', 'claude-opus-5-5', 620, 70));
    switchOnAiDrafting();
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'rating' => 2, 'author_name' => 'Ravi K', 'title' => 'Slow', 'body' => 'Nobody called back for a week']);

    app(Reputation::class)->suggestReply($item, $this->manager, 'Give our helpline 1800 123 4567');

    expect($item->fresh())
        ->status->toBe(ReputationStatus::Drafted)
        ->reply_draft->toBe('Sorry for the wait, Ravi. Please call our helpline 1800 123 4567 and we will sort it out today.')
        ->reply_draft_by_ai->toBeTrue()
        ->drafted_by_user_id->toBe($this->manager->id)
        ->approved_at->toBeNull()
        ->and($ai->prompts[0]->instructions)->toContain('replies from '.$item->workspace->name.' to online reviews')
        ->and($ai->prompts[0]->input)->toBe(implode("\n", [
            'Platform: Google Business Profile',
            'Kind: review',
            'Rating: 2 out of 5',
            'Reviewer\'s name as shown: Ravi K',
            '',
            '<review>',
            "Slow\nNobody called back for a week",
            '</review>',
            '',
            'The team\'s guidance for this reply: Give our helpline 1800 123 4567',
        ]));

    $this->reputation->draftReply($item, 'Sorry for the wait, Ravi. Our branch manager will call you today.', $this->manager);

    expect($item->fresh()->reply_draft_by_ai)->toBeFalse();

    $this->reputation->approveReply($item->fresh(), $this->manager);

    expect($item->fresh()->status)->toBe(ReputationStatus::Approved);
});

it('suggests no reply for a closed item, while AI drafting is off, or when the AI declines, saying why', function () {
    $ai = aiAnswers(new AiDraftFailed('The AI declined to draft this. Write it yourself.', AiOutcome::Refused, 'claude-opus-5-5', 700, 12));
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id]);

    expect(fn () => app(Reputation::class)->suggestReply($item, $this->manager))->toThrow(ValidationException::class, 'AI drafting is switched off in organization settings.');

    switchOnAiDrafting();
    $this->reputation->draftReply($item, 'Our own draft', $this->manager);

    expect(fn () => app(Reputation::class)->suggestReply($item, $this->manager))->toThrow(ValidationException::class, 'The AI declined to draft this. Write it yourself.')
        ->and($item->fresh())->reply_draft->toBe('Our own draft')->reply_draft_by_ai->toBeFalse();

    $this->reputation->close($item, 'Spam', $this->manager);

    expect(fn () => app(Reputation::class)->suggestReply($item->fresh(), $this->manager))->toThrow(ValidationException::class, 'This item is closed. Reopen it to reply.')
        ->and($ai->prompts)->toHaveCount(1);
});

it('asks for approval again after a redraft, from a member who approves content', function () {
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id]);
    $analyst = User::factory()->role(UserRole::Analyst)->create();

    $this->reputation->draftReply($item, 'First draft', $this->manager);

    expect(fn () => $this->reputation->approveReply($item, $analyst))->toThrow(ValidationException::class, 'approve content');

    $this->reputation->approveReply($item, $this->manager);
    $this->reputation->draftReply($item, 'Second draft', $this->manager);

    expect($item->fresh())->status->toBe(ReputationStatus::Drafted)->approved_at->toBeNull()->reply_draft->toBe('Second draft');
});

it('closes items that need no response and reopens them', function () {
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id]);

    expect(fn () => $this->reputation->close($item, ' ', $this->manager))->toThrow(ValidationException::class);

    $this->reputation->close($item, 'Spam from a competitor', $this->manager);

    expect($item->fresh())->status->toBe(ReputationStatus::NotNeeded)->response_due_at->toBeNull()
        ->and(fn () => $this->reputation->draftReply($item, 'Reply', $this->manager))->toThrow(ValidationException::class);

    $this->reputation->reopen($item, $this->manager);

    expect($item->fresh())->status->toBe(ReputationStatus::New)->response_due_at->toDateTimeString()->toBe(now()->addDay()->toDateTimeString());
});

it('lets a member correct the sentiment, changing when a response is due', function () {
    $item = $this->reputation->record($this->source, ['rating' => 4, 'body' => 'Good, but the agent was rude about fees']);

    $this->reputation->setSentiment($item, Sentiment::Negative, $this->manager);

    expect($item->fresh())->sentiment->toBe(Sentiment::Negative)->sentiment_source->toBe(ReputationItem::SentimentFromMember)
        ->response_due_at->toDateTimeString()->toBe(now()->addDay()->toDateTimeString());

    $mention = $this->reputation->record(ReputationSource::factory()->create(['platform' => ReputationPlatform::News]), ['body' => 'Acme opens a branch in Nashik']);
    $this->reputation->setSentiment($mention, Sentiment::Negative, $this->manager);

    expect($mention->fresh()->status)->toBe(ReputationStatus::NotNeeded);
});

it('assigns items only to marketing managers who see the client', function () {
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id]);
    $limited = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $limited->id)->sole()->workspaces()->sync([Workspace::factory()->create()->id]);

    expect(fn () => $this->reputation->assign($item, User::factory()->role(UserRole::Analyst)->create(), $this->manager))->toThrow(ValidationException::class)
        ->and(fn () => $this->reputation->assign($item, $limited, $this->manager))->toThrow(ValidationException::class);

    expect($this->reputation->assign($item, $this->manager, $this->manager)->assigned_user_id)->toBe($this->manager->id);
});

it('imports an export, skipping rows already recorded and reporting bad ones', function () {
    $path = tempnam(sys_get_temp_dir(), 'reviews').'.csv';
    file_put_contents($path, implode("\n", [
        'Review ID,Reviewer,Star rating,Comment,Review date',
        'r1,Asha,FIVE,Smooth process,2026-12-01T10:00:00Z',
        'r2,Ravi,2,Nobody called back,03/12/2026',
        'r3,Meena,7,Odd,2026-12-02',
        'r4,Imran,4,,2026-12-31',
        'r1,Asha,FIVE,Smooth process,2026-12-01T10:00:00Z',
    ]));

    $result = app(ReputationImporter::class)->import($this->source, $path, 'reviews.csv', $this->manager);
    unlink($path);

    expect($result)->toMatchArray(['imported' => 2, 'duplicates' => 1, 'failed' => 2])
        ->and(collect($result['errors'])->pluck('row')->all())->toBe([4, 5])
        ->and(ReputationItem::query()->where('external_id', 'r2')->sole())
        ->rating->toBe(2)
        ->published_at->equalTo(CarbonImmutable::parse('2026-12-03', 'Asia/Kolkata'))->toBeTrue();
});

it('refuses an export without text or ratings', function () {
    $path = tempnam(sys_get_temp_dir(), 'reviews').'.csv';
    file_put_contents($path, "Name,Date\nAsha,2026-12-01\n");

    expect(fn () => app(ReputationImporter::class)->import($this->source, $path, 'reviews.csv', $this->manager))->toThrow(ValidationException::class, 'needs a column');
    unlink($path);
});

it('sums up ratings, open and overdue items, and how fast they were answered', function () {
    ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'rating' => 5, 'sentiment' => Sentiment::Positive, 'status' => ReputationStatus::Responded, 'created_at' => now()->subHours(10), 'published_at' => now()->subHours(12), 'responded_at' => now()->subHours(6)]);
    ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'rating' => 2, 'status' => ReputationStatus::Responded, 'created_at' => now()->subHours(10), 'published_at' => now()->subHours(10), 'responded_at' => now()->subHours(8)]);
    ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'rating' => 1, 'response_due_at' => now()->subHour()]);
    ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'rating' => null, 'kind' => ReputationKind::Mention, 'sentiment' => Sentiment::Positive, 'status' => ReputationStatus::NotNeeded, 'response_due_at' => null]);
    ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'rating' => 1, 'published_at' => now()->subDays(100)]);

    expect(app(ReputationReport::class)->summary(now()->subDays(90)->toImmutable()))->toBe([
        'reviews' => 3,
        'average_rating' => 2.7,
        'open' => 2,
        'overdue' => 1,
        'negative' => 2,
        'needed_response' => 3,
        'responded' => 2,
        'response_rate' => 66.7,
        'median_response_hours' => 3.0,
        'competitor_mentions' => 0,
        'share_of_voice' => null,
    ]);
});
