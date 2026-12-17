<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\ListeningTermKind;
use App\Enums\Plan;
use App\Enums\ReputationKind;
use App\Enums\ReputationPlatform;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\ListeningTerm;
use App\Models\Organization;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Models\Workspace;
use App\Providers\AppServiceProvider;
use App\Services\Clients\ClientReports;
use App\Services\Reputation\Listening;
use App\Services\Reputation\ListeningMention;
use App\Services\Reputation\ListeningProvider;
use App\Services\Reputation\ListeningSync;
use App\Services\Reputation\Reputation;
use App\Services\Reputation\ReputationImporter;
use App\Services\Reputation\ReputationReport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    $this->organization->update(['timezone' => 'Asia/Kolkata']);
    Notification::fake();
    $this->listening = app(Listening::class);
    $this->reputation = app(Reputation::class);
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->source = ReputationSource::factory()->create(['platform' => ReputationPlatform::Listening, 'name' => 'Listening']);
    $this->workspaceId = $this->source->workspace_id;
});

/**
 * A listening provider answering each request with what `$answer` gives
 * for the terms asked, and keeping what it was asked.
 *
 * @param  Closure(list<string>): iterable<ListeningMention>  $answer
 */
function fakeListeningProvider(Closure $answer): ListeningProvider
{
    $provider = new class($answer) implements ListeningProvider
    {
        /** @var list<array{organization: ?int, terms: list<string>, since: string}> */
        public array $calls = [];

        public function __construct(private Closure $answer) {}

        public function mentions(array $terms, CarbonImmutable $since): iterable
        {
            $this->calls[] = ['organization' => TenantContext::id(), 'terms' => $terms, 'since' => $since->toIso8601String()];

            return ($this->answer)($terms);
        }
    };

    app()->instance(ListeningProvider::class, $provider);

    return $provider;
}

function listenedMention(string $id, string $body, string $publishedAt = '2026-12-16 09:00', ?string $channel = 'Instagram'): ListeningMention
{
    return new ListeningMention($id, $body, CarbonImmutable::parse($publishedAt, 'Asia/Kolkata'), "https://social.example/p/{$id}", 'Asha', $channel);
}

it('tracks a term as a hashtag, handle or words, matched in any case', function (string $term, ListeningTermKind $kind) {
    $tracked = $this->listening->track($this->workspaceId, "  {$term} ", null, $this->manager)['term'];

    expect($tracked)
        ->kind->toBe($kind)
        ->term->toBe($term)
        ->normalized->toBe(mb_strtolower($term))
        ->competitor->toBeNull()
        ->is_active->toBeTrue();
})->with([
    ['#AcmeLoans', ListeningTermKind::Hashtag],
    ['@acme.loans', ListeningTermKind::Handle],
    ['Acme Home Loans', ListeningTermKind::Keyword],
]);

it('refuses a term written in a way it cannot be found', function (string $term, string $message) {
    expect(fn () => $this->listening->track($this->workspaceId, $term, null, $this->manager))->toThrow(ValidationException::class, $message);
})->with([
    'a hashtag with a space' => ['#acme loans', 'A hashtag is'],
    'a bare hash' => ['#', 'A hashtag is'],
    'a handle ending in a dot' => ['@acme.', 'A handle is'],
    'a single letter' => ['a', 'Enter a name'],
    'more than 100 characters' => [str_repeat('loans ', 17), 'Enter a name'],
]);

it('finds a term only as a whole', function (string $term, string $text, bool $found) {
    ListeningTerm::factory()->term($term)->create(['workspace_id' => $this->workspaceId]);

    expect($this->listening->matching($this->workspaceId, $text)->isNotEmpty())->toBe($found);
})->with([
    ['#acmeloans', 'Loving #AcmeLoans today', true],
    ['#acmeloans', 'Try #acmeloansfast', false],
    ['#acmeloans', 'Visit acmeloans.example', false],
    ['@acme', 'Thanks @Acme.', true],
    ['@acme', 'Thanks @acme.official', false],
    ['@acme', 'Write to help@acme', false],
    ['Acme Home Loans', "acme   home\nloans called back", true],
    ['Acme Home Loans', 'AcmeHome Loans', false],
    ['acme', 'Rates at #acme are low', true],
    ['acme', 'Acmecorp rates', false],
    ['acme', 'Superacme rates', false],
    ['émile', 'Merci ÉMILE !', true],
]);

it('tracks a term once per client, in any case, up to the limit', function () {
    config(['fynnhub.listening.max_terms_per_client' => 2]);
    $this->listening->track($this->workspaceId, '#AcmeLoans', null, $this->manager);

    expect(fn () => $this->listening->track($this->workspaceId, '#acmeloans', 'Rival Loans', $this->manager))->toThrow(ValidationException::class, 'already tracks');

    $this->listening->track(Workspace::factory()->create()->id, '#acmeloans', null, $this->manager);
    $this->listening->track($this->workspaceId, '@acmeloans', null, $this->manager);

    expect(fn () => $this->listening->track($this->workspaceId, 'Acme Home Loans', null, $this->manager))->toThrow(ValidationException::class, 'up to 2 active terms')
        ->and(ListeningTerm::query()->where('workspace_id', $this->workspaceId)->pluck('term')->all())->toBe(['#AcmeLoans', '@acmeloans']);
});

it('matches a new term to what the client already recorded, not to other clients\'', function () {
    $ours = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'body' => 'Slow again #AcmeLoans']);
    $titled = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'title' => '#acmeloans', 'body' => 'Fine.']);
    ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'body' => 'Nothing tracked here']);
    $theirs = ReputationItem::factory()->create(['reputation_source_id' => ReputationSource::factory()->create(['workspace_id' => Workspace::factory()->create()->id])->id, 'body' => '#acmeloans']);

    $result = $this->listening->track($this->workspaceId, '#acmeloans', null, $this->manager);

    expect($result['matched'])->toBe(2)
        ->and($result['term']->items()->pluck('reputation_items.id')->sort()->values()->all())->toBe([$ours->id, $titled->id])
        ->and($theirs->terms()->exists())->toBeFalse()
        ->and($ours->fresh()->status)->toBe(ReputationStatus::New)
        ->and(AuditLog::query()->where('action', 'listening.term_added')->sole()->description)->toBe('Tracking #acmeloans');
});

it('puts mentions naming only competitors in the inbox as needing no response', function () {
    $own = ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspaceId]);
    ListeningTerm::factory()->term('Zed Finance')->competitor('Zed Finance')->create(['workspace_id' => $this->workspaceId]);
    $rival = ListeningTerm::factory()->term('@rivalloans')->competitor('Rival Loans')->create(['workspace_id' => $this->workspaceId]);

    $aboutRival = $this->reputation->record($this->source, ['body' => 'Terrible, slow service at @rivalloans', 'channel' => 'X']);
    $aboutBoth = $this->reputation->record($this->source, ['title' => 'Zed Finance', 'body' => 'It and @RivalLoans were both slow']);
    $comparing = $this->reputation->record($this->source, ['body' => 'Left @rivalloans for #acmeloans, terrible wait', 'channel' => str_repeat('n', 120)]);
    $review = $this->reputation->record(ReputationSource::factory()->create(['workspace_id' => $this->workspaceId]), ['body' => 'Worse than Zed Finance', 'rating' => 2]);

    expect($aboutRival)
        ->kind->toBe(ReputationKind::Mention)
        ->competitor->toBe('Rival Loans')
        ->channel->toBe('X')
        ->status->toBe(ReputationStatus::NotNeeded)
        ->response_due_at->toBeNull()
        ->closed_reason->toBe('A mention of a competitor (Rival Loans).')
        ->and($aboutRival->terms->modelKeys())->toBe([$rival->id])
        ->and($aboutBoth->competitor)->toBe('Rival Loans, Zed Finance')
        ->and($comparing)->competitor->toBeNull()->status->toBe(ReputationStatus::New)->channel->toBe(str_repeat('n', 100))
        ->and($comparing->terms->modelKeys())->toEqualCanonicalizing([$own->id, $rival->id])
        ->and($review)->competitor->toBeNull()->status->toBe(ReputationStatus::New)
        ->and(AuditLog::query()->where('action', 'reputation.recorded')->where('subject_id', $aboutRival->id)->sole()->description)->toEndWith('from Listening about Rival Loans');
});

it('matches only the client\'s active terms', function () {
    ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspaceId, 'is_active' => false]);
    ListeningTerm::factory()->term('@rivalloans')->competitor('Rival Loans')->create(['workspace_id' => Workspace::factory()->create()->id]);

    $item = $this->reputation->record($this->source, ['body' => 'Awful, slow @rivalloans and #acmeloans']);

    expect($item->terms()->exists())->toBeFalse()
        ->and($item->competitor)->toBeNull()
        ->and($item->status)->toBe(ReputationStatus::New);
});

it('keeps a reopened competitor mention open when its sentiment is corrected', function () {
    ListeningTerm::factory()->term('@rivalloans')->competitor('Rival Loans')->create(['workspace_id' => $this->workspaceId]);
    $item = $this->reputation->record($this->source, ['body' => 'Great rates at @rivalloans']);

    $this->reputation->reopen($item, $this->manager);
    $this->reputation->setSentiment($item->fresh(), Sentiment::Negative, $this->manager);

    expect($item->fresh())
        ->status->toBe(ReputationStatus::New)
        ->response_due_at->equalTo(now()->addHours(24))->toBeTrue()
        ->competitor->toBe('Rival Loans');
});

it('pauses a term and, when tracked again, matches what arrived meanwhile', function () {
    config(['fynnhub.listening.max_terms_per_client' => 1]);
    $term = $this->listening->track($this->workspaceId, '#acmeloans', null, $this->manager)['term'];

    $this->listening->pause($term, $this->manager);
    $meanwhile = $this->reputation->record($this->source, ['body' => 'Quick approval #acmeloans']);

    expect($meanwhile->terms()->exists())->toBeFalse()
        ->and(fn () => $this->listening->pause($term, $this->manager))->toThrow(ValidationException::class, 'already paused');

    $other = $this->listening->track($this->workspaceId, '#acmehome', null, $this->manager)['term'];

    expect(fn () => $this->listening->resume($term, $this->manager))->toThrow(ValidationException::class, 'up to 1 active terms');

    $this->listening->pause($other, $this->manager);

    expect($this->listening->resume($term, $this->manager)['matched'])->toBe(1)
        ->and($meanwhile->terms()->pluck('listening_terms.id')->all())->toBe([$term->id])
        ->and(fn () => $this->listening->resume($term->fresh(), $this->manager))->toThrow(ValidationException::class, 'already tracked');
});

it('reads where a listening tool found each mention and matches its rows', function () {
    ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspaceId]);
    ListeningTerm::factory()->term('@rivalloans')->competitor('Rival Loans')->create(['workspace_id' => $this->workspaceId]);
    $path = tempnam(sys_get_temp_dir(), 'mentions').'.csv';
    file_put_contents($path, "Mention ID,Date,Snippet,Author,Platform,URL\nm-1,2026-12-15 10:00,Got my loan fast #acmeloans,Asha,Instagram,https://social.example/p/1\nm-2,2026-12-15 11:00,Slow and rude @rivalloans,Ravi,X,https://social.example/p/2\n");

    $result = app(ReputationImporter::class)->import($this->source, $path, 'mentions.csv', $this->manager);
    unlink($path);

    $items = ReputationItem::query()->with('terms')->orderBy('external_id')->get();

    expect($result)->toMatchArray(['imported' => 2, 'failed' => 0])
        ->and($items->pluck('channel')->all())->toBe(['Instagram', 'X'])
        ->and($items->pluck('kind')->all())->toBe([ReputationKind::Mention, ReputationKind::Mention])
        ->and($items->map(fn (ReputationItem $item): array => $item->terms->pluck('term')->all())->all())->toBe([['#acmeloans'], ['@rivalloans']])
        ->and($items->pluck('competitor')->all())->toBe([null, 'Rival Loans']);
});

it('leaves competitor mentions out of the client\'s figures and gives its share of voice', function () {
    $own = ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspaceId]);
    $rival = ListeningTerm::factory()->term('#rivalloans')->competitor('Rival Loans')->create(['workspace_id' => $this->workspaceId]);
    $item = function (array $attributes, ?ListeningTerm $term = null): ReputationItem {
        $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'kind' => ReputationKind::Mention, 'rating' => null, ...$attributes]);
        $term?->items()->attach($item->id, ['organization_id' => $item->organization_id]);

        return $item;
    };
    $item(['sentiment' => Sentiment::Negative], $own);
    $item(['sentiment' => Sentiment::Positive, 'status' => ReputationStatus::NotNeeded, 'response_due_at' => null], $own);
    $item(['sentiment' => Sentiment::Negative]);
    $item(['sentiment' => Sentiment::Negative, 'competitor' => 'Rival Loans', 'status' => ReputationStatus::NotNeeded, 'response_due_at' => null], $rival);
    $item(['sentiment' => Sentiment::Negative, 'competitor' => 'Rival Loans', 'response_due_at' => now()->subHour()], $rival);
    $item(['sentiment' => Sentiment::Negative, 'competitor' => 'Rival Loans', 'status' => ReputationStatus::NotNeeded, 'response_due_at' => null, 'published_at' => now()->subDays(40)], $rival);

    $summary = app(ReputationReport::class)->summary(now()->subDays(30)->toImmutable(), $this->workspaceId);

    expect($summary)->toMatchArray([
        'negative' => 2,
        'needed_response' => 2,
        'open' => 3,
        'overdue' => 1,
        'competitor_mentions' => 2,
    ])
        ->and($summary['share_of_voice'])->toBe(50.0);

    $rival->delete();

    $withoutCompetitors = app(ReputationReport::class)->summary(now()->subDays(30)->toImmutable(), $this->workspaceId);

    expect($withoutCompetitors['competitor_mentions'])->toBe(2)
        ->and($withoutCompetitors['share_of_voice'])->toBeNull();
});

it('shows share of voice in a client report only when there is one', function () {
    $figures = fn (?float $share): array => ['modules' => ['reputation' => true], 'current' => ['share_of_voice' => $share], 'previous' => ['share_of_voice' => null]];

    expect(collect(ClientReports::lines($figures(62.5)))->firstWhere('label', 'Share of voice against tracked competitors'))->toBe(['label' => 'Share of voice against tracked competitors', 'current' => '62.5%', 'previous' => '—'])
        ->and(collect(ClientReports::lines($figures(null)))->firstWhere('label', 'Share of voice against tracked competitors'))->toBeNull();
});

it('fetches nothing until a listening provider is configured', function () {
    ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspaceId]);

    expect(app(ListeningSync::class)->isAvailable())->toBeFalse()
        ->and(app(ListeningSync::class)->run())->toBe(['clients' => 0, 'recorded' => 0, 'duplicates' => 0, 'skipped' => 0, 'failed' => []]);

    $this->artisan('fynnhub:listening-sync')->expectsOutputToContain('No listening provider is configured')->assertSuccessful();
});

it('brings mentions of each client\'s active terms into its listening source, from where it left off', function () {
    ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspaceId]);
    ListeningTerm::factory()->term('#oldoffer')->create(['workspace_id' => $this->workspaceId, 'is_active' => false]);
    ListeningTerm::factory()->term('@rivalloans')->competitor('Rival Loans')->create(['workspace_id' => $this->workspaceId]);
    $withoutListening = Workspace::factory()->create();
    ReputationSource::factory()->create(['workspace_id' => $withoutListening->id]);
    ListeningTerm::factory()->term('#otherclient')->create(['workspace_id' => $withoutListening->id]);
    ReputationSource::factory()->create(['workspace_id' => Workspace::factory()->create()->id, 'platform' => ReputationPlatform::Listening, 'name' => 'Listening']);
    $switchedOff = Workspace::factory()->create();
    ReputationSource::factory()->create(['workspace_id' => $switchedOff->id, 'platform' => ReputationPlatform::Listening, 'name' => 'Listening', 'is_active' => false]);
    ListeningTerm::factory()->term('#switchedoff')->create(['workspace_id' => $switchedOff->id]);
    $provider = fakeListeningProvider(fn (array $terms): array => [
        listenedMention('m-1', 'Approved in a day #acmeloans', '2026-12-16 09:00'),
        listenedMention('m-2', 'Rude staff at @rivalloans', '2026-12-15 18:00', 'X'),
    ]);

    expect(app(ListeningSync::class)->run())->toBe(['clients' => 1, 'recorded' => 2, 'duplicates' => 0, 'skipped' => 0, 'failed' => []])
        ->and($provider->calls)->toBe([['organization' => $this->organization->id, 'terms' => ['#acmeloans', '@rivalloans'], 'since' => '2026-12-10T05:30:00+00:00']])
        ->and($this->source->items()->orderBy('external_id')->get(['external_id', 'channel', 'competitor', 'kind', 'url'])->toArray())->toBe([
            ['external_id' => 'm-1', 'channel' => 'Instagram', 'competitor' => null, 'kind' => 'mention', 'url' => 'https://social.example/p/m-1'],
            ['external_id' => 'm-2', 'channel' => 'X', 'competitor' => 'Rival Loans', 'kind' => 'mention', 'url' => 'https://social.example/p/m-2'],
        ]);

    expect(app(ListeningSync::class)->run())->toMatchArray(['recorded' => 0, 'duplicates' => 2])
        ->and($provider->calls[1]['since'])->toBe('2026-12-15T03:30:00+00:00');
});

it('takes at most the configured number of mentions a run and skips those it cannot record', function () {
    config(['fynnhub.listening.max_mentions_per_run' => 3]);
    ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspaceId]);
    fakeListeningProvider(fn (): Generator => (function (): Generator {
        yield listenedMention('m-1', 'Fast #acmeloans');
        yield listenedMention('m-2', 'Tomorrow #acmeloans', '2026-12-18 09:00');
        yield listenedMention('m-3', 'Good #acmeloans');
        yield listenedMention('m-4', 'Too many #acmeloans');
    })());

    expect(app(ListeningSync::class)->run())->toMatchArray(['recorded' => 2, 'skipped' => 1])
        ->and($this->source->items()->pluck('external_id')->sort()->values()->all())->toBe(['m-1', 'm-3']);
});

it('raises an alert naming the clients the provider failed for, without its query string, and clears it once it answers', function () {
    ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspaceId]);
    $failing = Workspace::factory()->create(['name' => 'Zen Loans']);
    ReputationSource::factory()->create(['workspace_id' => $failing->id, 'platform' => ReputationPlatform::Listening, 'name' => 'Listening']);
    ListeningTerm::factory()->term('#zenloans')->create(['workspace_id' => $failing->id]);
    $down = true;
    fakeListeningProvider(function (array $terms) use (&$down): array {
        if ($down && $terms === ['#zenloans']) {
            throw new RuntimeException('cURL error 28: timed out for https://listening.example/search?key=secret-key-123&q=zenloans');
        }

        return [listenedMention('m-'.$terms[0], "Quick {$terms[0]}")];
    });

    $result = app(ListeningSync::class)->run();

    expect($result)->toMatchArray(['clients' => 2, 'recorded' => 1, 'failed' => ['Zen Loans: cURL error 28: timed out for https://listening.example/search']])
        ->and(Alert::query()->where('key', ListeningSync::AlertKey)->sole())
        ->severity->toBe(AlertSeverity::Warning)
        ->status->toBe(AlertStatus::Open)
        ->title->toBe('Mentions could not be fetched for 1 client')
        ->message->not->toContain('secret-key-123');

    $down = false;
    app(ListeningSync::class)->run();

    expect(Alert::query()->where('key', ListeningSync::AlertKey)->sole()->status)->toBe(AlertStatus::Resolved);
});

it('fetches for organisations whose plan includes reviews and mentions', function () {
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, function (): void {
        $source = ReputationSource::factory()->create(['platform' => ReputationPlatform::Listening, 'name' => 'Listening']);
        ListeningTerm::factory()->term('#trialbrand')->create(['workspace_id' => $source->workspace_id]);
    });
    ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspaceId]);
    $provider = fakeListeningProvider(fn (): array => []);

    $this->artisan('fynnhub:listening-sync')->assertSuccessful();

    expect(array_column($provider->calls, 'organization'))->toBe([$this->organization->id]);
});

it('uses the listening provider named in the configuration', function () {
    $adapter = (new class implements ListeningProvider
    {
        public function mentions(array $terms, CarbonImmutable $since): iterable
        {
            return [];
        }
    })::class;
    $connect = function (?string $name) use ($adapter): bool {
        app()->offsetUnset(ListeningProvider::class);
        config(['fynnhub.listening.provider' => $name, 'fynnhub.listening.providers' => ['acme' => $adapter, 'other' => ListeningSync::class]]);
        (new AppServiceProvider(app()))->register();

        return app()->bound(ListeningProvider::class);
    };

    expect($connect(null))->toBeFalse()
        ->and($connect('unknown'))->toBeFalse()
        ->and($connect('other'))->toBeFalse()
        ->and($connect('acme'))->toBeTrue()
        ->and(app(ListeningProvider::class))->toBeInstanceOf($adapter);
});
