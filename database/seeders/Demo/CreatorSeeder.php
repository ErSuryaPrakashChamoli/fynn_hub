<?php

namespace Database\Seeders\Demo;

use App\Enums\ContentFormat;
use App\Enums\CreatorAudienceSource;
use App\Enums\CreatorCampaignStatus;
use App\Enums\CreatorCollaborationStatus;
use App\Enums\CreatorPlatform;
use App\Models\Creator;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorDeliverable;
use App\Services\Creators\CreatorBriefs;
use App\Services\Creators\CreatorCampaigns;
use App\Services\Creators\CreatorContentReviews;
use App\Services\Creators\CreatorFiles;
use App\Services\Creators\CreatorProfiles;

/**
 * Creators: people to work with, their audiences, and a campaign from the
 * brief to verified figures and payment.
 */
class CreatorSeeder extends DemoModuleSeeder
{
    public const string CampaignName = 'Millet month with creators';

    public function guide(): array
    {
        return [
            'Marketing → Creators' => 'Four creators with audience figures',
            'Marketing → Creator Campaigns' => 'A live campaign: brief approved and sent, a draft to review, published posts, payments, tracking codes',
        ];
    }

    public function run(): void
    {
        $creators = $this->creators();
        $campaign = $this->campaign();

        $this->collaborations($campaign, $creators);

        $this->at($this->daysAgo(3), fn () => CreatorCampaign::query()->create([
            'workspace_id' => $this->client(self::RetailClient)->getKey(),
            'name' => 'Summer drinks (idea)',
            'objective' => 'Plan three creators for the summer range.',
            'status' => CreatorCampaignStatus::Planning,
            'budget' => 60000,
            'currency' => 'INR',
            'tracking_code' => app(CreatorCampaigns::class)->campaignCode('Summer drinks'),
            'created_by_user_id' => $this->member('social')->getKey(),
        ]));
    }

    /**
     * @return array<string, Creator>
     */
    private function creators(): array
    {
        $profiles = app(CreatorProfiles::class);
        $by = $this->member('social');
        $creators = [];

        foreach ([
            'tanvi' => ['Tanvi Bhatt', CreatorPlatform::Instagram, 'tanvicooks.example', 48_200, 'Food', 'Pune', 18000, 5.4],
            'omkar' => ['Omkar Shinde', CreatorPlatform::YouTube, 'omkarkitchen.example', 91_000, 'Food', 'Mumbai', 42000, 3.8],
            'rhea' => ['Rhea Dsouza', CreatorPlatform::Instagram, 'rheawellness.example', 23_400, 'Wellness', 'Bengaluru', 12000, 6.9],
            'kabir' => ['Kabir Anand', CreatorPlatform::Instagram, 'kabireats.example', 156_000, 'Food', 'Delhi', 75000, 2.1],
        ] as $key => [$name, $platform, $handle, $followers, $niche, $city, $fee, $engagement]) {
            $creators[$key] = $this->at($this->daysAgo(50), function () use ($profiles, $by, $name, $platform, $handle, $followers, $niche, $city, $fee, $engagement, $key): Creator {
                $creator = Creator::query()->create([
                    'name' => $name,
                    'platform' => $platform,
                    'handle' => $handle,
                    'profile_url' => 'https://www.'.$platform->value.'.com/'.$handle,
                    'followers' => $followers,
                    'niche' => $niche,
                    'city' => $city,
                    'languages' => 'English, Hindi',
                    'email' => self::email('creator.'.$key),
                    'usual_fee' => $fee,
                    'is_active' => true,
                    'created_by_user_id' => $by->getKey(),
                ]);
                $profiles->recordAudience($creator, [
                    'profile' => $platform->value.'|'.$creator->handle,
                    'as_of' => $this->date(0),
                    'source' => CreatorAudienceSource::CreatorReported,
                    'followers' => $followers,
                    'average_views' => (int) ($followers * 0.4),
                    'engagement_rate' => $engagement,
                    'female_percent' => 62,
                    'male_percent' => 38,
                    'india_percent' => 91,
                ], null, null, $by);

                return $creator;
            });
        }

        $profiles->add($creators['tanvi'], ['platform' => CreatorPlatform::YouTube, 'handle' => 'tanvicooks.example', 'followers' => 9100], $by);

        return $creators;
    }

    private function campaign(): CreatorCampaign
    {
        $campaigns = app(CreatorCampaigns::class);
        $briefs = app(CreatorBriefs::class);
        $social = $this->member('social');
        $manager = $this->member('manager');

        $campaign = $this->at($this->daysAgo(36), fn (): CreatorCampaign => CreatorCampaign::query()->create([
            'workspace_id' => $this->client(self::RetailClient)->getKey(),
            'name' => self::CampaignName,
            'objective' => 'Get home cooks to try millets once a week.',
            'status' => CreatorCampaignStatus::Planning,
            'starts_on' => $this->date(-8),
            'ends_on' => $this->date(-50),
            'budget' => 120000,
            'currency' => 'INR',
            'tracking_code' => $campaigns->campaignCode('Millet month'),
            'landing_url' => 'https://www.greenleaf.example/millets',
            'created_by_user_id' => $social->getKey(),
        ]));

        $this->at($this->daysAgo(35), fn () => $briefs->save($campaign, "Cook one everyday dish with a GreenLeaf millet.\nShow the pack once. Say what you really think.\nDo not make health claims.", 'Use the paid partnership label and #ad', $social));
        $this->at($this->daysAgo(34), fn () => $briefs->approve($campaign, $manager));
        $this->at($this->daysAgo(28), fn () => $campaigns->changeCampaignStatus($campaign, CreatorCampaignStatus::Live, $manager));

        return $campaign->refresh();
    }

    /**
     * @param  array<string, Creator>  $creators
     */
    private function collaborations(CreatorCampaign $campaign, array $creators): void
    {
        $campaigns = app(CreatorCampaigns::class);
        $by = $this->member('social');

        // Finished: two posts, checked figures, paid in full.
        $tanvi = $this->signed($campaign, $creators['tanvi'], 18000, 27);
        foreach ([[18, 'Millet dosa, step by step', 21400, 1630, 240], [11, 'Lunchbox with foxtail millet', 17900, 1210, 180]] as [$daysAgo, $title, $views, $engagements, $clicks]) {
            $post = $this->published($tanvi, $title, $daysAgo);
            $this->at($this->daysAgo($daysAgo - 4), fn () => $campaigns->recordMetrics($post->refresh(), ['views' => $views, 'reach' => (int) ($views * 0.8), 'engagements' => $engagements, 'clicks' => $clicks], false, null, $by));
            $this->at($this->daysAgo($daysAgo - 5), fn () => $campaigns->recordMetrics($post->refresh(), ['views' => $views - 300, 'reach' => (int) ($views * 0.79), 'engagements' => $engagements - 12, 'clicks' => $clicks], true, 'Insights shared on a video call', $by));
        }
        $this->at($this->daysAgo(26), fn () => $campaigns->recordPayment($tanvi->refresh(), 9000, $this->date(0), $by));
        $this->at($this->daysAgo(5), fn () => $campaigns->recordPayment($tanvi->refresh(), 9000, $this->date(0), $by));
        $this->at($this->daysAgo(4), fn () => $campaigns->changeCollaborationStatus($tanvi->refresh(), CreatorCollaborationStatus::Completed, [], $by));

        // Signed: one video published, a second draft waiting for review.
        $omkar = $this->signed($campaign, $creators['omkar'], 40000, 20);
        $video = $this->published($omkar, 'I cooked millets for a week', 7);
        $this->at($this->daysAgo(3), fn () => $campaigns->recordMetrics($video->refresh(), ['views' => 38800, 'engagements' => 2140, 'clicks' => 460], false, null, $by));
        $this->at($this->daysAgo(19), fn () => $campaigns->recordPayment($omkar->refresh(), 20000, $this->date(0), $by));
        $short = $this->at($this->daysAgo(6), fn (): CreatorDeliverable => $campaigns->addDeliverable($omkar->refresh(), ['platform' => CreatorPlatform::YouTube, 'format' => ContentFormat::Reel, 'title' => 'Sixty-second ragi cookies', 'due_on' => $this->date(-5)], $by));
        $this->draft($short, 1);

        // Still talking.
        $rhea = $this->at($this->daysAgo(6), fn (): CreatorCollaboration => $campaigns->addCreator($campaign, $creators['rhea'], ['fee' => 12000, 'notes' => 'Wants to try the product first.'], $by));
        $this->at($this->daysAgo(4), fn () => $campaigns->changeCollaborationStatus($rhea, CreatorCollaborationStatus::Negotiating, [], $by));

        $kabir = $this->at($this->daysAgo(26), fn (): CreatorCollaboration => $campaigns->addCreator($campaign, $creators['kabir'], ['fee' => 75000], $by));
        $this->at($this->daysAgo(24), fn () => $campaigns->changeCollaborationStatus($kabir, CreatorCollaborationStatus::Declined, [], $by));
    }

    private function signed(CreatorCampaign $campaign, Creator $creator, int $fee, int $daysAgo): CreatorCollaboration
    {
        $campaigns = app(CreatorCampaigns::class);
        $by = $this->member('social');
        $collaboration = $this->at($this->daysAgo($daysAgo + 3), fn (): CreatorCollaboration => $campaigns->addCreator($campaign, $creator, ['fee' => $fee], $by));
        $this->at($this->daysAgo($daysAgo + 2), fn () => $campaigns->changeCollaborationStatus($collaboration, CreatorCollaborationStatus::Negotiating, [], $by));

        return $this->at($this->daysAgo($daysAgo), function () use ($campaigns, $collaboration, $fee, $by): CreatorCollaboration {
            $campaigns->changeCollaborationStatus($collaboration, CreatorCollaborationStatus::Contracted, ['fee' => $fee, 'signed_on' => $this->date(0), 'terms' => 'Two posts, usage rights for six months, half now and half after the last post.'], $by);

            return app(CreatorBriefs::class)->markSent($collaboration->refresh(), $by);
        });
    }

    private function published(CreatorCollaboration $collaboration, string $title, int $daysAgo): CreatorDeliverable
    {
        $campaigns = app(CreatorCampaigns::class);
        $by = $this->member('social');
        $platform = $collaboration->creator->platform;
        $content = $this->at($this->daysAgo($daysAgo + 2, '10:00'), fn (): CreatorDeliverable => $campaigns->addDeliverable($collaboration->refresh(), [
            'platform' => $platform,
            'format' => $platform === CreatorPlatform::YouTube ? ContentFormat::Video : ContentFormat::Reel,
            'title' => $title,
            'due_on' => $this->date(-2),
        ], $by));
        $this->draft($content, $daysAgo + 1, approve: true);
        $this->at($this->daysAgo($daysAgo), fn () => $campaigns->publish($content->refresh(), 'https://www.'.$platform->value.'.com/'.$collaboration->creator->handle.'/demo-'.$content->getKey(), $this->date(0), $by));

        return $content;
    }

    /**
     * The file a creator sent for review: here, a still picture.
     */
    private function draft(CreatorDeliverable $content, int $daysAgo, bool $approve = false): void
    {
        $reviews = app(CreatorContentReviews::class);
        $path = 'creator-files/demo/draft-'.$content->getKey().'.png';
        $this->storeImage(CreatorFiles::disk(), $path, [204, 92, 60], [244, 233, 205]);

        $file = $this->at($this->daysAgo($daysAgo, '12:00'), fn () => $reviews->submit($content->refresh(), $path, 'draft-'.$content->getKey().'.png', 'Sample draft: a still from the video', $this->member('social')));
        $this->markAsSampleFile($file);

        if ($approve) {
            $this->at($this->daysAgo($daysAgo, '16:00'), fn () => $reviews->review($file->refresh(), true, 'Good to go.', $this->member('manager')));
        }
    }
}
