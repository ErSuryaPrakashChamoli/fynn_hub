<?php

namespace App\Services\Social;

use App\Enums\AlertSeverity;
use App\Enums\PublicationMode;
use App\Enums\PublicationStatus;
use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Jobs\PublishContent;
use App\Models\Asset;
use App\Models\AssetVersion;
use App\Models\Publication;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\ContentNotification;
use App\Services\Audit\AuditLogger;
use App\Services\Monitoring\AlertManager;
use App\Services\Social\Publishers\GoogleBusinessPublisher;
use App\Services\Social\Publishers\MetaGraphPublisher;
use App\Services\Social\Publishers\PublishResult;
use App\Services\Social\Publishers\SocialPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Sends scheduled posts when they are due. Each post is claimed once
 * (conditional update), then published by the account's publisher, or
 * handed to a person when it is posted by hand. Temporary failures are
 * retried a few times; a post whose outcome is unknown waits for a person
 * to confirm instead of being sent again. Every post succeeds or fails on
 * its own, so one channel failing never holds back the others.
 */
class PublishingEngine
{
    public function __construct(
        private AuditLogger $audit,
        private AlertManager $alerts,
        private SocialAccountManager $accounts,
        private SocialInsights $insights,
    ) {}

    /**
     * Claim the current organization's due posts and queue them.
     */
    public function dispatchDue(): int
    {
        $this->recoverStuck();

        $dispatched = 0;
        $due = Publication::query()
            ->where('status', PublicationStatus::Scheduled)
            ->where('scheduled_for', '<=', now())
            ->orderBy('scheduled_for')
            ->limit(200)
            ->pluck('id');

        foreach ($due as $id) {
            $claimed = Publication::query()
                ->whereKey($id)
                ->where('status', PublicationStatus::Scheduled)
                ->where('scheduled_for', '<=', now())
                ->update([
                    'status' => PublicationStatus::Publishing,
                    'attempts' => DB::raw('attempts + 1'),
                    'last_attempt_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($claimed === 1) {
                PublishContent::dispatch((int) $id);
                $dispatched++;
            }
        }

        return $dispatched;
    }

    /**
     * Publish one claimed post.
     */
    public function publish(Publication $publication): void
    {
        $publication->refresh();

        if ($publication->status !== PublicationStatus::Publishing) {
            return;
        }

        $account = $publication->socialAccount;

        if ($account->status !== SocialAccountStatus::Active) {
            $this->fail($publication, "\"{$account->name}\" cannot post: {$account->status->getLabel()}.".($account->last_error === null ? '' : ' '.$account->last_error));

            return;
        }

        if ($publication->mode === PublicationMode::Manual) {
            $this->update($publication, PublicationStatus::AwaitingConfirmation);
            $this->notifyTeam($publication, "Time to post on {$account->platform->getLabel()} ({$account->name})", (string) ($publication->payload['text'] ?? ''));

            return;
        }

        $media = $this->media($publication);

        if ($media === null) {
            $this->fail($publication, 'An asset of this post is no longer available (archived, rights expired or file not clean).');

            return;
        }

        $result = $this->publisherFor($account->publisher)->publish($publication, $account, $media);

        match ($result->outcome) {
            PublishResult::Published => $this->published($publication, $result),
            PublishResult::Unconfirmed => $this->unconfirmed($publication, (string) $result->error),
            PublishResult::Retry => $this->retryLater($publication, (string) $result->error),
            default => $this->fail($publication, (string) $result->error, $result->accessProblem),
        };
    }

    /**
     * A person confirms the post went out, with its link.
     */
    public function confirm(Publication $publication, User $actor, ?string $url): void
    {
        $this->transition($publication, [PublicationStatus::AwaitingConfirmation, PublicationStatus::Failed], PublicationStatus::Published, [
            'external_url' => filled($url) ? mb_substr((string) $url, 0, 500) : null,
            'published_at' => now(),
            'confirmed_by_user_id' => $actor->getKey(),
            'last_error' => null,
        ], $actor);

        $this->alerts->resolve(self::alertKey($publication), 'Confirmed as published');
    }

    public function markFailed(Publication $publication, User $actor, string $reason): void
    {
        $this->transition($publication, [PublicationStatus::AwaitingConfirmation], PublicationStatus::Failed, ['last_error' => mb_substr($reason, 0, 1000)], $actor);
    }

    public function cancel(Publication $publication, User $actor): void
    {
        $this->transition($publication, [PublicationStatus::Scheduled], PublicationStatus::Cancelled, [], $actor);
    }

    /**
     * Try a failed post again, now.
     */
    public function retry(Publication $publication, User $actor): void
    {
        $this->transition($publication, [PublicationStatus::Failed], PublicationStatus::Scheduled, ['scheduled_for' => now(), 'attempts' => 0, 'last_error' => null], $actor);
        $this->alerts->resolve(self::alertKey($publication), 'Retried');
    }

    /**
     * Read today's figures of automatic posts from the last 30 days from
     * their platform, kept as figures of the day read from the platform.
     */
    public function refreshInsights(): int
    {
        $updated = 0;

        Publication::query()
            ->with('socialAccount.metaPage')
            ->where('status', PublicationStatus::Published)
            ->where('mode', PublicationMode::Automatic)
            ->whereNotNull('external_post_id')
            ->where('published_at', '>=', now()->subDays(30))
            ->each(function (Publication $publication) use (&$updated): void {
                $figures = $this->publisherFor($publication->socialAccount->publisher)->insights($publication->socialAccount, (string) $publication->external_post_id);

                if ($figures !== null) {
                    $this->insights->storeSynced($publication, $figures);
                    $updated++;
                }
            });

        return $updated;
    }

    /**
     * Read today's follower count of accounts posted to through an API.
     */
    public function refreshFollowers(): int
    {
        $updated = 0;

        SocialAccount::query()
            ->with('metaPage')
            ->where('publisher', '!=', PublisherKind::Manual)
            ->where('status', '!=', SocialAccountStatus::Disabled)
            ->each(function (SocialAccount $account) use (&$updated): void {
                $followers = $this->publisherFor($account->publisher)->followers($account);

                if ($followers !== null) {
                    $this->insights->storeSyncedFollowers($account, $followers);
                    $updated++;
                }
            });

        return $updated;
    }

    public static function alertKey(Publication $publication): string
    {
        return 'publication.failed.'.$publication->getKey();
    }

    /**
     * Posts left "publishing" by a worker that stopped: their outcome is
     * unknown, so a person checks them.
     */
    private function recoverStuck(): void
    {
        Publication::query()
            ->where('status', PublicationStatus::Publishing)
            ->where('last_attempt_at', '<', now()->subMinutes(15))
            ->each(fn (Publication $publication) => $this->unconfirmed($publication, 'Publishing stopped before an answer came back.'));
    }

    private function published(Publication $publication, PublishResult $result): void
    {
        $this->update($publication, PublicationStatus::Published, [
            'external_post_id' => $result->externalId,
            'external_url' => $result->url,
            'published_at' => now(),
            'last_error' => null,
        ]);
        $this->alerts->resolve(self::alertKey($publication), 'Published');
        $this->audit->log('publication.published', "\"{$publication->contentItem->title}\" published on {$publication->socialAccount->name}", $publication, ['external_post_id' => $result->externalId]);
    }

    private function unconfirmed(Publication $publication, string $error): void
    {
        $this->update($publication, PublicationStatus::AwaitingConfirmation, ['last_error' => mb_substr($error, 0, 1000)]);
        $this->notifyTeam($publication, "Check whether it was posted on {$publication->socialAccount->name}", $error);
    }

    private function retryLater(Publication $publication, string $error): void
    {
        $delays = (array) config('fynnhub.social.retry_minutes');

        if ($publication->attempts >= (int) config('fynnhub.social.max_attempts')) {
            $this->fail($publication, $error);

            return;
        }

        $this->update($publication, PublicationStatus::Scheduled, [
            'scheduled_for' => now()->addMinutes((int) ($delays[$publication->attempts - 1] ?? end($delays))),
            'last_error' => mb_substr($error, 0, 1000),
        ]);
    }

    private function fail(Publication $publication, string $error, bool $accessProblem = false): void
    {
        $this->update($publication, PublicationStatus::Failed, ['last_error' => mb_substr($error, 0, 1000)]);

        if ($accessProblem) {
            $this->accounts->flag($publication->socialAccount, $error);
        }

        $this->alerts->raise(
            self::alertKey($publication),
            AlertSeverity::Warning,
            "Post to {$publication->socialAccount->name} failed",
            "\"{$publication->contentItem->title}\": {$error}",
            context: ['publication_id' => $publication->getKey()],
        );
        $this->audit->log('publication.failed', "\"{$publication->contentItem->title}\" could not be published on {$publication->socialAccount->name}", $publication, ['error' => $error]);
        $this->notifyTeam($publication, "Post to {$publication->socialAccount->name} failed", $error);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function update(Publication $publication, PublicationStatus $status, array $attributes = []): void
    {
        $publication->forceFill(['status' => $status, ...$attributes])->save();
    }

    /**
     * @param  list<PublicationStatus>  $from
     * @param  array<string, mixed>  $attributes
     */
    private function transition(Publication $publication, array $from, PublicationStatus $to, array $attributes, User $actor): void
    {
        DB::transaction(function () use ($publication, $from, $to, $attributes, $actor): void {
            $locked = Publication::query()->lockForUpdate()->findOrFail($publication->getKey());

            if (! in_array($locked->status, $from, true)) {
                throw ValidationException::withMessages(['status' => "A post that is {$locked->status->getLabel()} cannot become {$to->getLabel()}."]);
            }

            $previous = $locked->status;
            $locked->forceFill(['status' => $to, ...$attributes])->save();
            $publication->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('publication.status_changed', "Post to {$locked->socialAccount->name} is now {$to->getLabel()}", $locked, ['from' => $previous->value, 'to' => $to->value], $actor);
        });
    }

    /**
     * The post's files, or null when one can no longer be used.
     *
     * @return list<AssetVersion>|null
     */
    private function media(Publication $publication): ?array
    {
        $ids = array_map(intval(...), $publication->payload['asset_ids'] ?? []);

        if ($ids === []) {
            return [];
        }

        $assets = Asset::query()->with('currentVersion')->whereKey($ids)->usable()->get()->keyBy('id');

        if ($assets->count() !== count($ids)) {
            return null;
        }

        return array_values(array_map(fn (int $id): AssetVersion => $assets[$id]->currentVersion, $ids));
    }

    private function publisherFor(PublisherKind $kind): SocialPublisher
    {
        return match ($kind) {
            PublisherKind::MetaGraph => app(MetaGraphPublisher::class),
            PublisherKind::GoogleBusinessProfile => app(GoogleBusinessPublisher::class),
            PublisherKind::Manual => throw new LogicException('Posts made by hand have no publisher.'),
        };
    }

    private function notifyTeam(Publication $publication, string $headline, ?string $detail): void
    {
        $item = $publication->contentItem;
        $recipients = collect([$item->assignee, $item->workspace?->accountManager, User::query()->find($publication->created_by_user_id)])
            ->filter(fn (?User $user): bool => $user !== null && $user->is_active !== false && $user->currentMembership() !== null)
            ->unique('id')
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $url = route('filament.admin.resources.content-items.view', ['tenant' => $item->organization?->slug, 'record' => $item->getKey()]);

        Notification::send($recipients, new ContentNotification($item, $headline, $detail === null ? null : mb_substr($detail, 0, 1000), $url));
    }
}
