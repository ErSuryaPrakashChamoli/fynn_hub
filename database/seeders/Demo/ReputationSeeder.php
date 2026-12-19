<?php

namespace Database\Seeders\Demo;

use App\Enums\ReputationPlatform;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Services\Reputation\Listening;
use App\Services\Reputation\Reputation;

/**
 * Reputation: reviews and mentions, replies written, approved and posted,
 * and the words FLI listens for.
 */
class ReputationSeeder extends DemoModuleSeeder
{
    public function guide(): array
    {
        return [
            'Marketing → Reviews and mentions' => 'Good and bad reviews: new, reply drafted, reply approved, answered',
            'Marketing → Review sources, Hashtags and competitors' => 'Google, Instagram and news for GreenLeaf, with a competitor\'s name tracked too',
        ];
    }

    public function run(): void
    {
        $client = $this->client(self::RetailClient);
        $reputation = app(Reputation::class);
        $listening = app(Listening::class);
        $marketer = $this->member('marketing');
        $manager = $this->member('manager');

        foreach ([['GreenLeaf Organics', null], ['#greenleafmillets', null], ['Earthly Grains', 'Earthly Grains']] as [$term, $competitor]) {
            $this->at($this->daysAgo(58), fn () => $listening->track($client->getKey(), $term, $competitor, $marketer));
        }

        $sources = [];

        foreach ([
            'google' => [ReputationPlatform::Google, 'Google: Indiranagar store'],
            'instagram' => [ReputationPlatform::Instagram, 'Instagram mentions'],
            'news' => [ReputationPlatform::News, 'News and blogs'],
        ] as $key => [$platform, $name]) {
            $sources[$key] = ReputationSource::query()->create([
                'workspace_id' => $client->getKey(),
                'platform' => $platform,
                'name' => $name,
                'is_active' => true,
                'created_by_user_id' => $marketer->getKey(),
            ]);
        }

        $answered = 'Thank you, %s. We have passed this on to the store team.';

        foreach ([
            // [source, days ago, author, stars, text, how far the reply got]
            ['google', 48, 'Sanjay M', 5, 'Fresh stock and helpful staff. The ragi flour is the best I have bought.', 'answered'],
            ['google', 41, 'Deepa R', 4, 'Good range. Parking is hard on weekends.', 'answered'],
            ['google', 33, 'Ankit V', 2, 'Waited twenty minutes to pay. Only one counter was open.', 'answered'],
            ['google', 26, 'Leela K', 5, 'They explained how to cook each millet. Lovely people.', 'answered'],
            ['google', 17, 'Mohit S', 5, 'Great quality, fair prices.', 'answered'],
            ['google', 9, 'Nisha P', 3, 'The delivery came a day late, but the food was fine.', 'approved'],
            ['google', 3, 'Rakesh T', 1, 'My order arrived with a torn pack and nobody picked up the phone.', 'drafted'],
            ['google', 1, 'Gita N', 5, 'My kids love the millet cookies!', null],
            ['instagram', 6, 'homecook.example', null, 'Tried the dosa mix from GreenLeaf Organics today and it was great #greenleafmillets', null],
            ['instagram', 2, 'foodie.example', null, 'Is the GreenLeaf Organics store open on Sunday?', null],
            ['news', 14, 'Sample City Times', null, 'Five local shops for millets: GreenLeaf Organics and Earthly Grains make the list.', null],
            ['news', 4, 'Sample Food Blog', null, 'Earthly Grains opens its second store this month.', null],
        ] as [$source, $daysAgo, $author, $stars, $text, $reply]) {
            $item = $this->at($this->daysAgo($daysAgo, '12:00'), fn (): ?ReputationItem => $reputation->record($sources[$source], [
                'author_name' => $author,
                'rating' => $stars,
                'body' => $text,
                'published_at' => $this->daysAgo(0, '10:00')->toIso8601String(),
            ], $marketer));

            if ($item === null || $reply === null) {
                continue;
            }

            $answer = $stars !== null && $stars <= 2
                ? "Sorry about this, {$author}. That is not how we want it to be. Please write to us and we will put it right."
                : sprintf($answered, $author);

            $this->at($this->daysAgo($daysAgo, '15:00'), function () use ($reputation, $item, $answer, $marketer, $manager, $reply): void {
                $reputation->assign($item, $marketer, $manager);
                $reputation->draftReply($item->refresh(), $answer, $marketer);

                if ($reply !== 'drafted') {
                    $reputation->approveReply($item->refresh(), $manager);
                }

                if ($reply === 'answered') {
                    $reputation->markResponded($item->refresh(), null, null, $marketer);
                }
            });
        }
    }
}
