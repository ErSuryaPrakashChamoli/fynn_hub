<?php

namespace App\Services\Seo;

use App\Enums\SeoDevice;

/**
 * A service that looks keywords up on Google as a searcher in a place
 * would, and lists the sites in the results with their positions. Checks
 * are sent first and read back later. None is configured until the owner
 * chooses a provider (O-11); positions then come from imports only.
 */
interface RankProvider
{
    /**
     * What the positions it finds are recorded under, next to "import".
     */
    public function source(): string;

    /**
     * Sends checks to run. Each answer, under the check's reference, is
     * the provider's task ID to read the result with, or why it refused
     * that check.
     *
     * @param  array<string, array{keyword: string, location: string, language: string, device: SeoDevice}>  $checks  by reference
     * @return array<string, array{task_id: ?string, error: ?string}>
     *
     * @throws RankProviderException when no check could be sent
     */
    public function submit(array $checks): array;

    /**
     * The result of a check sent before: its organic results, still
     * waiting, or failed.
     *
     * @throws RankProviderException when the result could not be read
     */
    public function result(string $taskId): RankResult;
}
