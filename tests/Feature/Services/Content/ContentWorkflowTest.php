<?php

use App\Enums\AiOutcome;
use App\Enums\AssetScanStatus;
use App\Enums\ContentStage;
use App\Enums\DeliverableStatus;
use App\Enums\ReviewDecision;
use App\Enums\ReviewStage;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\AiUsage;
use App\Models\Asset;
use App\Models\ContentItem;
use App\Models\Deliverable;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ContentNotification;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiReply;
use App\Services\Content\ContentWorkflow;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->designer = User::factory()->role(UserRole::Operations)->create();
    $this->workspace = Workspace::factory()->create(['account_manager_user_id' => $this->manager->id]);
    $this->client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $this->client->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->workflow = app(ContentWorkflow::class);
});

/**
 * A content item of the test workspace in the given stage, produced by the
 * designer.
 */
function contentIn(ContentStage $stage, array $attributes = []): ContentItem
{
    return ContentItem::factory()->stage($stage)->create([
        'workspace_id' => test()->workspace->id,
        'assigned_to_user_id' => test()->designer->id,
        ...$attributes,
    ]);
}

it('takes content from brief to the client\'s approval and delivers the linked deliverable', function () {
    $deliverable = Deliverable::factory()->create(['workspace_id' => $this->workspace->id]);
    $asset = Asset::factory()->withVersion()->create(['workspace_id' => $this->workspace->id]);
    $item = $this->workflow->create([
        'workspace_id' => $this->workspace->id,
        'deliverable_id' => $deliverable->id,
        'title' => 'Rate drop reel',
        'format' => 'reel',
        'brief' => 'Show the new rate.',
        'assigned_to_user_id' => $this->designer->id,
        'requires_client_approval' => true,
    ], $this->manager);
    expect($item->stage)->toBe(ContentStage::Briefed);

    $this->workflow->startProduction($item, $this->designer);
    expect($deliverable->fresh()->status)->toBe(DeliverableStatus::InProgress);

    $this->workflow->submit($item, $this->designer, 'Rates now from 8.35%', [$asset->id], 'First cut');
    Notification::assertSentTo($this->manager, ContentNotification::class);

    $this->workflow->reviewInternally($item, $this->manager, ReviewDecision::Approved);
    expect($item->fresh()->stage)->toBe(ContentStage::ClientReview);
    Notification::assertSentTo($this->client, ContentNotification::class);

    $this->workflow->reviewAsClient($item, $this->client, ReviewDecision::Approved, 'Looks good');

    expect($item->fresh())
        ->stage->toBe(ContentStage::Approved)
        ->approved_by_user_id->toBe($this->client->id)
        ->and($item->reviews()->orderBy('id')->pluck('stage')->all())->toBe([ReviewStage::Internal, ReviewStage::Client])
        ->and($deliverable->fresh())->status->toBe(DeliverableStatus::Approved)->approved_by_user_id->toBe($this->client->id);
});

it('keeps every submission as a version and needs a reason to send work back', function () {
    $item = contentIn(ContentStage::InProduction);
    $this->workflow->submit($item, $this->designer, 'Draft one', []);

    expect(fn () => $this->workflow->reviewInternally($item, $this->manager, ReviewDecision::ChangesRequested))->toThrow(ValidationException::class);

    $this->workflow->reviewInternally($item, $this->manager, ReviewDecision::ChangesRequested, 'Shorter headline');
    Notification::assertSentTo($this->designer, ContentNotification::class);
    $this->workflow->submit($item, $this->designer, 'Draft two', [], 'Shorter headline');

    expect($item->fresh())->stage->toBe(ContentStage::InternalReview)->current_version->toBe(2)->body->toBe('Draft two')
        ->and($item->versions()->orderBy('number')->pluck('body')->all())->toBe(['Draft one', 'Draft two']);
});

it('approves outright when the client does not need to approve', function () {
    $item = contentIn(ContentStage::InternalReview, ['requires_client_approval' => false, 'current_version' => 1]);

    $this->workflow->reviewInternally($item, $this->manager, ReviewDecision::Approved);

    expect($item->fresh())->stage->toBe(ContentStage::Approved)->approved_by_user_id->toBe($this->manager->id);
    Notification::assertNotSentTo($this->client, ContentNotification::class);
});

it('accepts only this client\'s clean assets with current rights', function (Closure $asset) {
    $item = contentIn(ContentStage::InProduction);

    expect(fn () => $this->workflow->submit($item, $this->designer, 'Copy', [$asset()->id]))->toThrow(ValidationException::class)
        ->and($item->fresh())->stage->toBe(ContentStage::InProduction)->current_version->toBe(0);
})->with([
    'another client\'s asset' => [fn () => Asset::factory()->withVersion()->create(['workspace_id' => Workspace::factory()->create()->id])],
    'quarantined file' => [fn () => Asset::factory()->withVersion(AssetScanStatus::Pending)->create(['workspace_id' => test()->workspace->id])],
    'expired rights' => [fn () => Asset::factory()->withVersion()->create(['workspace_id' => test()->workspace->id, 'rights_expire_on' => today()->subDay()])],
    'archived asset' => [fn () => Asset::factory()->withVersion()->create(['workspace_id' => test()->workspace->id, 'archived_at' => now()])],
]);

it('lets only the right people decide', function (Closure $decide) {
    $item = contentIn(ContentStage::ClientReview, ['current_version' => 1]);
    $internal = contentIn(ContentStage::InternalReview, ['current_version' => 1]);

    expect(fn () => $decide($this->workflow, $item, $internal))->toThrow(ValidationException::class)
        ->and($item->fresh()->stage)->toBe(ContentStage::ClientReview)
        ->and($internal->fresh()->stage)->toBe(ContentStage::InternalReview);
})->with([
    'a client reviewing internally' => [fn ($workflow, $item, $internal) => $workflow->reviewInternally($internal, test()->client, ReviewDecision::Approved)],
    'the designer approving for the client' => [fn ($workflow, $item, $internal) => $workflow->reviewAsClient($item, test()->designer, ReviewDecision::Approved)],
    'another client\'s user' => [function ($workflow, $item, $internal) {
        $stranger = User::factory()->role(UserRole::Client, test()->organization, WorkspaceAccess::Selected)->create();
        Membership::query()->where('user_id', $stranger->id)->sole()->workspaces()->sync([Workspace::factory()->create()->id]);

        $workflow->reviewAsClient($item, $stranger, ReviewDecision::Approved);
    }],
    'a decision in the wrong stage' => [fn ($workflow, $item, $internal) => $workflow->reviewAsClient($internal, test()->manager, ReviewDecision::Approved)],
]);

it('assigns work only to the content team', function () {
    $item = contentIn(ContentStage::Briefed);

    expect(fn () => $this->workflow->assign($item, $this->client->id, null, $this->manager))->toThrow(ValidationException::class)
        ->and($item->fresh()->assigned_to_user_id)->toBe($this->designer->id);
});

it('suggests copy from the brief without saving it, sending only the brief and the client\'s name', function () {
    $ai = aiAnswers(new AiReply("  Festive rates from 8.35%. Apply by [date] at [link].\n#HomeLoan  ", 'claude-opus-5-5', 540, 60));
    switchOnAiDrafting();
    $item = contentIn(ContentStage::InProduction, [
        'title' => 'Festive offer carousel', 'format' => 'carousel', 'platforms' => ['instagram', 'facebook'],
        'objective' => 'Home loan enquiries', 'brief' => 'Five slides on the festive rate.', 'body' => null,
    ]);

    $copy = app(ContentWorkflow::class)->suggestCopy($item, $this->designer, '  End with a call to apply  ');

    expect($copy)->toBe("Festive rates from 8.35%. Apply by [date] at [link].\n#HomeLoan")
        ->and($item->fresh())->body->toBeNull()->current_version->toBe(0)->stage->toBe(ContentStage::InProduction)
        ->and($ai->prompts[0]->instructions)->toContain('marketing copy for '.$this->workspace->name.':')
        ->and($ai->prompts[0]->input)->toBe(implode("\n", [
            'Format: Carousel',
            'Platforms: Instagram, Facebook',
            'Title: Festive offer carousel',
            'Objective: Home loan enquiries',
            '',
            '<brief>',
            'Five slides on the festive rate.',
            '</brief>',
            '',
            'The team\'s guidance for this draft: End with a call to apply',
        ]))
        ->and(AiUsage::query()->sole())->purpose->toBe('content.copy')->subject_id->toBe($item->id)->user_id->toBe($this->designer->id);
});

it('revises the current draft for the reviewer\'s requested changes', function () {
    $ai = aiAnswers(new AiReply('Revised copy', 'claude-opus-5-5', 600, 20));
    switchOnAiDrafting();
    $item = contentIn(ContentStage::InProduction, ['brief' => 'Festive rate post', 'platforms' => ['linkedin']]);
    $this->workflow->submit($item, $this->designer, 'Rates from 8.35%', []);
    $this->workflow->reviewInternally($item->fresh(), $this->manager, ReviewDecision::ChangesRequested, 'Mention the processing fee waiver');

    app(ContentWorkflow::class)->suggestCopy($item->fresh(), $this->designer);

    expect($ai->prompts[0]->input)->toEndWith("<current_draft>\nRates from 8.35%\n</current_draft>\n\nThe reviewer asked for these changes: Mention the processing fee waiver");
});

it('suggests copy only while the content can be submitted, and only when AI drafting is available', function (Closure $arrange, string $message) {
    aiAnswers(new AiDraftFailed('The AI declined to draft this. Write it yourself.', AiOutcome::Refused, 'claude-opus-5-5', 500, 5));
    $item = $arrange();

    expect(fn () => app(ContentWorkflow::class)->suggestCopy($item, $this->designer))->toThrow(ValidationException::class, $message)
        ->and($item->fresh()->body)->toBe($item->body);
})->with([
    'still an idea' => [function () {
        switchOnAiDrafting();

        return contentIn(ContentStage::Idea);
    }, 'only while the content is in production or back for changes'],
    'AI switched off' => [fn () => contentIn(ContentStage::InProduction), 'AI drafting is switched off in organization settings.'],
    'declined by the AI' => [function () {
        switchOnAiDrafting();

        return contentIn(ContentStage::InProduction);
    }, 'The AI declined to draft this. Write it yourself.'],
]);
