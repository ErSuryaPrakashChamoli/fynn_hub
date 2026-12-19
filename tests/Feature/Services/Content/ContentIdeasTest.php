<?php

use App\Enums\AiOutcome;
use App\Enums\ContentFormat;
use App\Enums\ContentPlatform;
use App\Enums\ContentStage;
use App\Enums\UserRole;
use App\Models\AiUsage;
use App\Models\Brand;
use App\Models\ContentItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiReply;
use App\Services\Content\ContentIdeas;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->member = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Finance']);
});

/**
 * @param  list<array<string, mixed>>  $ideas
 */
function ideasReply(array $ideas): AiReply
{
    return new AiReply(json_encode(['ideas' => $ideas]), 'claude-opus-5-5', 800, 400);
}

it('sends the brand, the platforms and recent titles, and saves nothing', function () {
    $ai = aiAnswers(ideasReply([
        ['title' => ' EMI explained in 30 seconds ', 'format' => 'Reel', 'platforms' => ['Instagram', 'radio'], 'objective' => 'Show how an EMI is made up.'],
        ['title' => str_repeat('x', 250), 'format' => 'hologram', 'platforms' => [], 'objective' => str_repeat('y', 300)],
        ['title' => '  ', 'format' => 'post', 'platforms' => [], 'objective' => 'No title'],
    ]));
    switchOnAiAnalysis();
    $brand = Brand::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme Loans', 'tagline' => '  ', 'description' => 'Home loans in Pune', 'tone_of_voice' => 'Plain and warm', 'guidelines' => 'Never say cheap']);
    ContentItem::factory()->create(['workspace_id' => $this->workspace->id, 'title' => 'Diwali offer']);
    ContentItem::factory()->create(['workspace_id' => Workspace::factory()->create()->id, 'title' => 'Someone else\'s post']);

    $ideas = app(ContentIdeas::class)->suggest($this->workspace, $brand, ['instagram', 'linkedin'], 3, $this->member, 'First-time buyers');

    expect($ideas)->toHaveCount(2)
        ->and($ideas[0])->toBe(['title' => 'EMI explained in 30 seconds', 'format' => 'reel', 'platforms' => ['instagram'], 'objective' => 'Show how an EMI is made up.'])
        ->and($ideas[1]['format'])->toBe('other')
        ->and(mb_strlen($ideas[1]['title']))->toBe(200)
        ->and(mb_strlen($ideas[1]['objective']))->toBe(255)
        ->and($ai->prompts[0]->input)->toBe("Client: Acme Finance\nIdeas wanted: 3\nPlatforms: Instagram, LinkedIn\n\n<brand>\nBrand: Acme Loans\nAbout: Home loans in Pune\nTone of voice: Plain and warm\nRules: Never say cheap\n</brand>\n\n<recent_content>\n- Diwali offer\n</recent_content>\n\nThe team's guidance for these ideas: First-time buyers")
        ->and(json_encode($ai->prompts[0]->schema))->not->toContain('Acme')
        ->and(ContentItem::query()->where('workspace_id', $this->workspace->id)->count())->toBe(1)
        ->and(AiUsage::query()->sole())->purpose->toBe('content.ideas')->workspace_id->toBe($this->workspace->id);
});

it('gives no more ideas than asked for, ten at the most', function (int $asked, int $given) {
    $ai = aiAnswers(ideasReply(array_map(fn (int $number): array => ['title' => "Idea {$number}", 'format' => 'post', 'platforms' => [], 'objective' => ''], range(1, 14))));
    switchOnAiAnalysis();

    expect(app(ContentIdeas::class)->suggest($this->workspace, null, [], $asked, $this->member))->toHaveCount($given)
        ->and($ai->prompts[0]->input)->toContain("Ideas wanted: {$given}")->toContain('Platforms: your choice')->not->toContain('<brand>');
})->with([[2, 2], [40, 10], [0, 1]]);

it('says so when the AI fails or has no ideas, and refuses another client\'s brand', function () {
    aiAnswers(new AiDraftFailed('The AI service is busy. Try again in a minute.', AiOutcome::Busy), ideasReply([]), new AiReply('{"other":1}', 'claude-opus-5-5', 1, 1));
    switchOnAiAnalysis();
    $ideas = app(ContentIdeas::class);
    $foreign = Brand::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);

    expect(fn () => $ideas->suggest($this->workspace, null, [], 3, $this->member))->toThrow(ValidationException::class, 'The AI service is busy.')
        ->and(fn () => $ideas->suggest($this->workspace, null, [], 3, $this->member))->toThrow(ValidationException::class, 'The AI had no ideas this time.')
        ->and(fn () => $ideas->suggest($this->workspace, null, [], 3, $this->member))->toThrow(ValidationException::class, 'The AI had no ideas this time.')
        ->and(fn () => $ideas->suggest($this->workspace, $foreign, [], 3, $this->member))->toThrow(ValidationException::class, 'Choose a brand of this client.')
        ->and(fn () => $ideas->keep($this->workspace, $foreign, [['title' => 'A', 'format' => 'post']], $this->member))->toThrow(ValidationException::class, 'Choose a brand of this client.')
        ->and(fn () => $ideas->keep($this->workspace, null, [], $this->member))->toThrow(ValidationException::class, 'Keep at least one idea');
});

it('keeps the chosen ideas as content at the idea stage', function () {
    $brand = Brand::factory()->create(['workspace_id' => $this->workspace->id]);

    $kept = app(ContentIdeas::class)->keep($this->workspace, $brand, [
        ['title' => ' EMI explained ', 'format' => ContentFormat::Reel, 'platforms' => [ContentPlatform::Instagram->value], 'objective' => ' Show how an EMI is made up. '],
        ['title' => 'Loan myths', 'format' => 'carousel', 'platforms' => [], 'objective' => ''],
    ], $this->member);

    expect($kept)->toHaveCount(2)
        ->and($kept[0]->fresh())
        ->workspace_id->toBe($this->workspace->id)
        ->brand_id->toBe($brand->id)
        ->title->toBe('EMI explained')
        ->format->toBe(ContentFormat::Reel)
        ->stage->toBe(ContentStage::Idea)
        ->platforms->toBe(['instagram'])
        ->objective->toBe('Show how an EMI is made up.')
        ->created_by_user_id->toBe($this->member->id)
        ->and($kept[1]->fresh()->objective)->toBeNull();
});
