<?php

namespace App\Services\Content;

use App\Enums\ContentFormat;
use App\Enums\ContentPlatform;
use App\Models\Brand;
use App\Models\ContentItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiDraftFailed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Content ideas suggested by the AI. Nothing is saved until a member has
 * read them, changed or dropped what they like, and kept the rest: those
 * become content items at the idea stage, without a brief.
 */
class ContentIdeas
{
    public const string Purpose = 'content.ideas';

    public const int Most = 10;

    /**
     * The recent titles sent so that they are not suggested again.
     */
    private const int RecentTitles = 30;

    public function __construct(private AiAssistant $ai, private ContentWorkflow $workflow) {}

    /**
     * @param  list<string>  $platforms  ContentPlatform values
     * @return list<array{title: string, format: string, platforms: list<string>, objective: string}>
     *
     * @throws ValidationException
     */
    public function suggest(Workspace $workspace, ?Brand $brand, array $platforms, int $count, User $actor, ?string $guidance = null): array
    {
        $this->assertBrandOf($workspace, $brand);

        $count = max(1, min(self::Most, $count));
        $prompt = IdeasPrompt::for(
            $workspace,
            $brand,
            $this->platforms($platforms),
            $count,
            ContentItem::query()->where('workspace_id', $workspace->getKey())->latest('id')->limit(self::RecentTitles)->pluck('title')->all(),
            mb_substr(trim((string) $guidance), 0, 500),
        );

        try {
            $answer = $this->ai->draftData(self::Purpose, $prompt, $brand ?? $workspace, $actor);
        } catch (AiDraftFailed $failure) {
            throw ValidationException::withMessages(['ideas' => $failure->getMessage()]);
        }

        $ideas = collect(is_array($answer['ideas'] ?? null) ? $answer['ideas'] : [])
            ->filter(fn (mixed $idea): bool => is_array($idea) && filled($idea['title'] ?? null))
            ->take($count)
            ->map(fn (array $idea): array => [
                'title' => mb_strimwidth(trim((string) $idea['title']), 0, 200, '…'),
                'format' => (ContentFormat::tryFrom(mb_strtolower((string) ($idea['format'] ?? ''))) ?? ContentFormat::Other)->value,
                'platforms' => array_map(fn (ContentPlatform $platform): string => $platform->value, $this->platforms((array) ($idea['platforms'] ?? []))),
                'objective' => mb_strimwidth(trim((string) ($idea['objective'] ?? '')), 0, 255, '…'),
            ])
            ->values()
            ->all();

        return $ideas === [] ? throw ValidationException::withMessages(['ideas' => 'The AI had no ideas this time. Try again with other guidance.']) : $ideas;
    }

    /**
     * Keep the ideas a member chose as content items.
     *
     * @param  list<array<string, mixed>>  $ideas
     * @return Collection<int, ContentItem>
     *
     * @throws ValidationException
     */
    public function keep(Workspace $workspace, ?Brand $brand, array $ideas, User $actor): Collection
    {
        $this->assertBrandOf($workspace, $brand);

        if ($ideas === []) {
            throw ValidationException::withMessages(['ideas' => 'Keep at least one idea, or close this without saving.']);
        }

        return DB::transaction(fn (): Collection => collect($ideas)->map(fn (array $idea): ContentItem => $this->workflow->create([
            'workspace_id' => $workspace->getKey(),
            'brand_id' => $brand?->getKey(),
            'title' => trim((string) $idea['title']),
            'format' => $idea['format'],
            'platforms' => array_values((array) ($idea['platforms'] ?? [])),
            'objective' => filled($idea['objective'] ?? null) ? trim((string) $idea['objective']) : null,
        ], $actor)));
    }

    private function assertBrandOf(Workspace $workspace, ?Brand $brand): void
    {
        if ($brand !== null && (int) $brand->workspace_id !== $workspace->getKey()) {
            throw ValidationException::withMessages(['brand_id' => 'Choose a brand of this client.']);
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<ContentPlatform>
     */
    private function platforms(array $values): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $value): ?ContentPlatform => $value instanceof ContentPlatform ? $value : ContentPlatform::tryFrom(mb_strtolower((string) $value)),
            $values,
        )));
    }
}
