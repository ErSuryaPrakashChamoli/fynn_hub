<?php

namespace Database\Factories;

use App\Enums\ListeningTermKind;
use App\Models\ListeningTerm;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ListeningTerm>
 */
class ListeningTermFactory extends Factory
{
    /**
     * The default workspace's own hashtag.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $term = '#acmeloans'.fake()->unique()->numberBetween(1, 99999);

        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'kind' => ListeningTermKind::Hashtag,
            'term' => $term,
            'normalized' => $term,
            'competitor' => null,
            'is_active' => true,
        ];
    }

    /**
     * Tracks the term given, its kind told from how it is written.
     */
    public function term(string $term): static
    {
        return $this->state(fn (): array => [
            'kind' => ListeningTermKind::of($term),
            'term' => $term,
            'normalized' => mb_strtolower($term),
        ]);
    }

    public function competitor(string $name): static
    {
        return $this->state(fn (): array => ['competitor' => $name]);
    }
}
