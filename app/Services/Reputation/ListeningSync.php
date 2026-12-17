<?php

namespace App\Services\Reputation;

use App\Enums\AlertSeverity;
use App\Enums\ReputationPlatform;
use App\Models\ListeningTerm;
use App\Models\ReputationSource;
use App\Services\Monitoring\AlertManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Brings new mentions of each client's tracked terms from the listening
 * provider into the client's listening source, where they land in the
 * reviews and mentions inbox like imported ones. A client takes part only
 * while it has an active listening source and active terms; nothing runs
 * until a provider is configured. Each run asks from a day before the
 * newest mention already recorded, so late arrivals are caught and the
 * overlap is skipped as already recorded.
 */
class ListeningSync
{
    public const string AlertKey = 'listening.sync_failed';

    public function __construct(private Container $container, private Reputation $reputation, private AlertManager $alerts) {}

    public function isAvailable(): bool
    {
        return $this->container->bound(ListeningProvider::class);
    }

    /**
     * Fetches for the current organization.
     *
     * @return array{clients: int, recorded: int, duplicates: int, skipped: int, failed: list<string>}
     */
    public function run(): array
    {
        $result = ['clients' => 0, 'recorded' => 0, 'duplicates' => 0, 'skipped' => 0, 'failed' => []];

        if (! $this->isAvailable()) {
            return $result;
        }

        $provider = $this->container->make(ListeningProvider::class);
        $sources = ReputationSource::query()
            ->where('platform', ReputationPlatform::Listening)
            ->where('is_active', true)
            ->with('workspace')
            ->orderBy('id')
            ->get()
            ->unique('workspace_id');
        $terms = ListeningTerm::query()
            ->whereIn('workspace_id', $sources->pluck('workspace_id'))
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->groupBy('workspace_id');

        foreach ($sources as $source) {
            $clientTerms = $terms->get($source->workspace_id);

            if ($clientTerms === null || $clientTerms->isEmpty()) {
                continue;
            }

            $result['clients']++;

            try {
                $this->fetch($provider, $source, $clientTerms->pluck('term')->values()->all(), $result);
            } catch (Throwable $exception) {
                report($exception);
                $result['failed'][] = $source->workspace->name.': '.self::withoutQueries($exception->getMessage());
            }
        }

        if ($result['failed'] === []) {
            $this->alerts->resolve(self::AlertKey, 'Mentions fetched');
        } else {
            $this->alerts->raise(
                self::AlertKey,
                AlertSeverity::Warning,
                'Mentions could not be fetched for '.count($result['failed']).' '.Str::plural('client', count($result['failed'])),
                implode('; ', $result['failed']).'. Mentions of their tracked terms are not coming in until the listening provider answers again.',
            );
        }

        return $result;
    }

    /**
     * @param  list<string>  $terms
     * @param  array{clients: int, recorded: int, duplicates: int, skipped: int, failed: list<string>}  $result
     */
    private function fetch(ListeningProvider $provider, ReputationSource $source, array $terms, array &$result): void
    {
        $newest = $source->items()->max('published_at');
        $since = $newest === null
            ? CarbonImmutable::now()->subDays((int) config('fynnhub.listening.first_sync_days'))
            : CarbonImmutable::parse($newest)->subDay();
        $limit = (int) config('fynnhub.listening.max_mentions_per_run');
        $taken = 0;

        foreach ($provider->mentions($terms, $since) as $mention) {
            if (++$taken > $limit) {
                break;
            }

            try {
                $this->reputation->record($source, $mention->toRecord()) === null ? $result['duplicates']++ : $result['recorded']++;
            } catch (ValidationException) {
                $result['skipped']++;
            }
        }
    }

    /**
     * The provider's message without query strings, where a key may be.
     */
    private static function withoutQueries(string $message): string
    {
        return Str::limit((string) preg_replace('#(https?://[^\s?]+)\?\S*#i', '$1', $message), 200);
    }
}
