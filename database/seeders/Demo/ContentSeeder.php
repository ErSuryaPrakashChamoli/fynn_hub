<?php

namespace Database\Seeders\Demo;

use App\Enums\AssetRights;
use App\Enums\AssetScanStatus;
use App\Enums\ContentFormat;
use App\Enums\ContentTaskKind;
use App\Enums\PublisherKind;
use App\Enums\ReviewDecision;
use App\Enums\SocialPlatform;
use App\Enums\TaskStatus;
use App\Models\Asset;
use App\Models\AssetCollection;
use App\Models\Brand;
use App\Models\ContentItem;
use App\Models\Publication;
use App\Models\SocialAccount;
use App\Models\Workspace;
use App\Services\Content\AssetLibrary;
use App\Services\Content\ContentTasks;
use App\Services\Content\ContentWorkflow;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Social\PublicationScheduler;
use App\Services\Social\PublishingEngine;
use App\Services\Social\SocialAccountManager;
use App\Services\Social\SocialInsights;

/**
 * Content: files in the library, content at every stage from idea to
 * published, the posting calendar, and how posts did.
 */
class ContentSeeder extends DemoModuleSeeder
{
    /**
     * @var array<string, Asset>
     */
    private array $files = [];

    /**
     * @var array<string, SocialAccount>
     */
    private array $accounts = [];

    public function guide(): array
    {
        return [
            'Content → Asset library, Collections' => 'Pictures with usage rights, one collection',
            'Content → Content' => 'GreenLeaf posts at every stage: idea, brief, production, reviews, changes wanted, approved',
            'Content → Publishing, Content calendar' => 'Posts published last month, one to confirm, and two in the days ahead',
            'Content → Social accounts' => 'Followers and how posts did. Posted by hand here; connect Meta or Google to post from FLI',
        ];
    }

    public function run(): void
    {
        $client = $this->client(self::RetailClient);

        $this->assets($client);
        $this->socialAccounts($client);
        $this->publishedPosts($client);
        $this->workInProgress($client);
    }

    private function assets(Workspace $client): void
    {
        $library = app(AssetLibrary::class);
        $disk = (string) config('fynnhub.assets.disk');
        $designer = $this->member('designer');

        foreach ([
            'millet' => ['Millet harvest at sunrise', [232, 178, 92], [96, 72, 40], AssetRights::Owned, null],
            'pantry' => ['Pantry shelf', [58, 125, 68], [244, 233, 205], AssetRights::ClientSupplied, null],
            'recipe' => ['Breakfast bowl recipe', [244, 233, 205], [204, 92, 60], AssetRights::Owned, null],
            'farmer' => ['Farmer portrait (stock photo)', [120, 160, 190], [70, 90, 60], AssetRights::Stock, 20],
        ] as $key => [$title, $top, $bottom, $rights, $expiresInDays]) {
            $path = 'assets/demo/'.$key.'.png';
            $this->storeImage($disk, $path, $top, $bottom);
            $asset = $this->at($this->daysAgo(55), function () use ($library, $client, $title, $rights, $expiresInDays, $path, $key, $designer): Asset {
                $asset = $library->create([
                    'workspace_id' => $client->getKey(),
                    'title' => $title,
                    'description' => 'Sample picture.',
                    'tags' => ['sample', $key],
                    'rights' => $rights,
                    'rights_holder' => $rights === AssetRights::Stock ? 'Sample stock library' : 'GreenLeaf Organics',
                    'rights_expire_on' => $expiresInDays === null ? null : now()->addDays(55 + $expiresInDays)->toDateString(),
                    'shared_with_client' => true,
                ], $path, $key.'.png', $designer);
                $library->applyScan($asset->versions()->latest('id')->firstOrFail(), new ScanResult(AssetScanStatus::Clean, 'Sample file made by the demo seeder'));

                return $asset->refresh();
            });
            $this->files[$key] = $asset;
        }

        AssetCollection::query()->create(['workspace_id' => $client->getKey(), 'name' => 'Millet launch', 'description' => 'Everything for next month\'s launch.'])
            ->assets()->attach([$this->files['millet']->getKey(), $this->files['recipe']->getKey()]);
    }

    private function socialAccounts(Workspace $client): void
    {
        $manager = app(SocialAccountManager::class);
        $insights = app(SocialInsights::class);
        $by = $this->member('marketing');

        foreach ([
            'instagram' => [SocialPlatform::Instagram, 'GreenLeaf on Instagram', 'greenleaf.example', 11_800, 14_250],
            'facebook' => [SocialPlatform::Facebook, 'GreenLeaf on Facebook', 'greenleaf.example', 6_400, 6_910],
        ] as $key => [$platform, $name, $handle, $before, $now]) {
            $account = $this->at($this->daysAgo(60), fn (): SocialAccount => $manager->create([
                'workspace_id' => $client->getKey(),
                'platform' => $platform,
                'name' => $name,
                'handle' => $handle,
                'publisher' => PublisherKind::Manual,
            ], $by));

            for ($week = 8; $week >= 0; $week--) {
                $followers = (int) round($now - ($now - $before) * $week / 8);
                $this->at($this->daysAgo($week * 7 + 1, '18:00'), fn () => $insights->recordAccount($account, ['as_of' => $this->date(0), 'followers' => $followers], $this->member('social')));
            }

            $this->accounts[$key] = $account;
        }
    }

    private function publishedPosts(Workspace $client): void
    {
        $posts = [
            // [days ago, title, copy, hashtags, file, reach, likes, comments, shares, saves]
            [38, 'Meet the millets', 'Five small grains, one big family. Which one is in your kitchen?', '#millets #greenleaf', 'millet', 8400, 512, 44, 61, 120],
            [31, 'Breakfast in ten minutes', 'Foxtail millet, banana, a spoon of peanut butter. Done.', '#breakfast #recipe', 'recipe', 12100, 940, 88, 210, 415],
            [24, 'Inside our pantry', 'What we keep, and how long it lasts. Save this for your next shop.', '#pantry #greenleaf', 'pantry', 6900, 388, 25, 47, 230],
            [12, 'A day on the farm', 'The sun is up, and so is Ramesh. Thirty years of growing ragi.', '#farmtotable', 'farmer', 9800, 701, 63, 95, 88],
            [5, 'Three ways with ragi', 'Dosa, porridge, cookies. Tell us your favourite.', '#ragi #recipe', 'recipe', 10400, 822, 102, 164, 301],
        ];

        foreach ($posts as [$daysAgo, $title, $copy, $hashtags, $file, $reach, $likes, $comments, $shares, $saves]) {
            $item = $this->approvedPost($client, $daysAgo + 7, $title, $copy, $file);

            foreach (['instagram' => 1.0, 'facebook' => 0.35] as $key => $factor) {
                $publication = $this->schedule($item, $key, $daysAgo + 2, $daysAgo, $hashtags);
                $this->at($this->daysAgo($daysAgo, '18:05'), fn (): int => app(PublishingEngine::class)->dispatchDue());
                $this->at($this->daysAgo($daysAgo, '18:20'), fn () => app(PublishingEngine::class)->confirm($publication->refresh(), $this->member('social'), "https://www.{$key}.com/greenleaf.example/p/demo{$daysAgo}"));
                $this->at($this->daysAgo(max(1, $daysAgo - 4), '18:00'), fn () => app(SocialInsights::class)->recordPost($publication->refresh(), [
                    'as_of' => $this->date(0),
                    'reach' => (int) ($reach * $factor),
                    'views' => (int) ($reach * $factor * 1.3),
                    'likes' => (int) ($likes * $factor),
                    'comments' => (int) ($comments * $factor),
                    'shares' => (int) ($shares * $factor),
                    'saves' => (int) ($saves * $factor),
                ], $this->member('social')));
            }
        }

        // Due yesterday evening: a person posts it and then confirms it here.
        $waiting = $this->approvedPost($client, 6, 'Why we soak grains', 'Soaking makes them quicker to cook. Eight hours, cool water, that is all.', 'millet');
        $this->schedule($waiting, 'instagram', 2, 1, '#kitchentips');
        $this->at($this->daysAgo(1, '18:05'), fn (): int => app(PublishingEngine::class)->dispatchDue());

        // In the days ahead.
        $next = $this->approvedPost($client, 4, 'Gift boxes are here', 'Three boxes, one for every kind of cook.', 'pantry');
        $this->schedule($next, 'instagram', 1, -2, '#giftbox');
        $this->schedule($next, 'facebook', 1, -3, null);
    }

    private function workInProgress(Workspace $client): void
    {
        $workflow = app(ContentWorkflow::class);
        $tasks = app(ContentTasks::class);
        $manager = $this->member('manager');
        $writer = $this->member('writer');
        $designer = $this->member('designer');

        $this->item($client, 2, 'Behind the scenes: packing day', ContentFormat::Reel, brief: null);
        $this->item($client, 3, 'Millet myths, answered', ContentFormat::Carousel, brief: 'Five myths, one slide each. Light tone. No health claims.', planInDays: 12);

        $production = $this->item($client, 4, 'Launch teaser: new millet snacks', ContentFormat::Reel, brief: 'Fifteen seconds. Show the crunch, not the pack.', planInDays: 9);
        $this->at($this->daysAgo(3), function () use ($tasks, $production, $writer, $designer, $manager): void {
            $script = $tasks->add($production, ContentTaskKind::Script, 'Write the 15-second script', $writer, $this->date(1), '2', $manager);
            $tasks->add($production, ContentTaskKind::VideoEdit, 'Edit and add captions', $designer, $this->date(-3), '5', $manager);
            $tasks->move($script, TaskStatus::Done, $writer);
        });

        $internal = $this->draft($client, 4, 'Label guide: what "organic" means', 'What the logo on the pack means, in four lines.', 'pantry');

        $withClient = $this->draft($client, 5, 'Founder\'s note for the new year', 'Farah on what we learnt this year, and what is next.', 'farmer');
        $this->at($this->daysAgo(2, '15:00'), fn () => $workflow->reviewInternally($withClient->refresh(), $manager, ReviewDecision::Approved));

        $changes = $this->draft($client, 8, 'Weekend offer', 'Two packs for the price of one, this weekend only.', 'recipe');
        $this->at($this->daysAgo(5, '15:00'), fn () => $workflow->reviewInternally($changes->refresh(), $manager, ReviewDecision::Approved));
        $this->at($this->daysAgo(4, '10:00'), fn () => $workflow->reviewAsClient($changes->refresh(), $this->member('client.greenleaf'), ReviewDecision::ChangesRequested, 'The offer is on the 500 g pack only. Please say so.'));

        // A lead client's ad, approved inside the agency only.
        $this->at($this->daysAgo(15), fn () => $workflow->create([
            'workspace_id' => $this->client(self::LendingClient)->getKey(),
            'title' => 'Rate change: new ad copy',
            'format' => ContentFormat::AdCreative,
            'brief' => 'Four ads. The rate is 8.35%, with "subject to eligibility" under it.',
            'platforms' => [SocialPlatform::Facebook->value, SocialPlatform::Instagram->value],
            'assigned_to_user_id' => $writer->getKey(),
            'reviewer_user_id' => $manager->getKey(),
            'requires_client_approval' => false,
        ], $manager));
    }

    private function item(Workspace $client, int $daysAgo, string $title, ContentFormat $format, ?string $brief, ?int $planInDays = null): ContentItem
    {
        return $this->at($this->daysAgo($daysAgo, '10:00'), fn (): ContentItem => app(ContentWorkflow::class)->create([
            'workspace_id' => $client->getKey(),
            'brand_id' => Brand::query()->where('workspace_id', $client->getKey())->value('id'),
            'title' => $title,
            'format' => $format,
            'objective' => 'Awareness',
            'brief' => $brief,
            'platforms' => [SocialPlatform::Instagram->value, SocialPlatform::Facebook->value],
            'planned_publish_on' => $planInDays === null ? null : now()->addDays($planInDays)->toDateString(),
            'due_on' => $planInDays === null ? null : now()->addDays(max(1, $planInDays - 3))->toDateString(),
            'assigned_to_user_id' => $this->member('writer')->getKey(),
            'reviewer_user_id' => $this->member('manager')->getKey(),
            'requires_client_approval' => true,
        ], $this->member('manager')));
    }

    /**
     * Content written and waiting for the agency's own review.
     */
    private function draft(Workspace $client, int $daysAgo, string $title, string $copy, string $file): ContentItem
    {
        $workflow = app(ContentWorkflow::class);
        $writer = $this->member('writer');
        $item = $this->item($client, $daysAgo, $title, ContentFormat::Post, 'One picture and a short caption.', planInDays: 7);

        $this->at($this->daysAgo($daysAgo - 1, '11:00'), fn () => $workflow->startProduction($item, $writer));
        $this->at($this->daysAgo($daysAgo - 2, '16:00'), fn () => $workflow->submit($item->refresh(), $writer, $copy, [$this->files[$file]->getKey()], 'First draft'));

        return $item->refresh();
    }

    private function approvedPost(Workspace $client, int $daysAgo, string $title, string $copy, string $file): ContentItem
    {
        $workflow = app(ContentWorkflow::class);
        $item = $this->draft($client, $daysAgo, $title, $copy, $file);

        $this->at($this->daysAgo($daysAgo - 2, '17:00'), fn () => $workflow->reviewInternally($item, $this->member('manager'), ReviewDecision::Approved));
        $this->at($this->daysAgo($daysAgo - 3, '09:30'), fn () => $workflow->reviewAsClient($item->refresh(), $this->member('client.greenleaf'), ReviewDecision::Approved, 'Lovely.'));

        return $item->refresh();
    }

    private function schedule(ContentItem $item, string $account, int $plannedDaysAgo, int $goesOutDaysAgo, ?string $hashtags): Publication
    {
        return $this->at($this->daysAgo($plannedDaysAgo, '12:00'), fn (): Publication => app(PublicationScheduler::class)->schedule(
            $item,
            $this->accounts[$account],
            $this->daysAgo($goesOutDaysAgo - $plannedDaysAgo, '18:00'),
            ['hashtags' => $hashtags],
            $this->member('social'),
        ));
    }
}
