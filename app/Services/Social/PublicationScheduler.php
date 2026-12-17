<?php

namespace App\Services\Social;

use App\Enums\ContentStage;
use App\Enums\PublicationMode;
use App\Enums\PublicationStatus;
use App\Enums\SocialAccountStatus;
use App\Models\Asset;
use App\Models\AssetVersion;
use App\Models\ContentItem;
use App\Models\ContentVariant;
use App\Models\Publication;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Schedules approved content to a client's social accounts. Each account
 * gets its own variant (copy, title, hashtags, assets, cover, link; the
 * master's when left empty), checked against the platform's limits before
 * anything is queued. The same approved version goes to an account once;
 * daily limits hold. A post still waiting to go out can be moved to
 * another time; it keeps its idempotency key, so it is still sent once.
 */
class PublicationScheduler
{
    public function __construct(private SocialCapabilities $capabilities, private AuditLogger $audit) {}

    /**
     * Hashtags a post may carry, without more than this many.
     */
    public const int MaxHashtags = 60;

    /**
     * @param  array{body?: ?string, title?: ?string, hashtags?: list<string>|string|null, asset_ids?: ?list<int|string>, cover_asset_id?: int|string|null, link_url?: ?string}  $variant
     */
    public function schedule(ContentItem $item, SocialAccount $account, CarbonInterface $at, array $variant, User $actor): Publication
    {
        if ($item->stage !== ContentStage::Approved) {
            throw ValidationException::withMessages(['content' => 'Only approved content can be scheduled.']);
        }

        if ($account->workspace_id !== $item->workspace_id) {
            throw ValidationException::withMessages(['social_account_id' => 'Choose an account of this client.']);
        }

        if ($account->status !== SocialAccountStatus::Active) {
            throw ValidationException::withMessages(['social_account_id' => "\"{$account->name}\" cannot post right now: {$account->status->getLabel()}."]);
        }

        if ($at->lt(now()->subMinutes(5))) {
            throw ValidationException::withMessages(['scheduled_for' => 'Choose a time from now on.']);
        }

        $body = filled($variant['body'] ?? null) ? mb_substr((string) $variant['body'], 0, 20000) : null;
        $title = filled($variant['title'] ?? null) ? mb_substr(trim((string) $variant['title']), 0, 200) : null;
        $hashtags = self::hashtags($variant['hashtags'] ?? null);
        $variantAssets = array_values(array_unique(array_map(intval(...), $variant['asset_ids'] ?? [])));
        $coverId = filled($variant['cover_asset_id'] ?? null) ? (int) $variant['cover_asset_id'] : null;
        $link = filled($variant['link_url'] ?? null) ? (string) $variant['link_url'] : null;
        $text = self::withHashtags($body ?? (string) $item->body, $hashtags);
        $postTitle = $title ?? ($account->platform->limits()['title_limit'] !== null ? $item->title : null);
        $assetIds = $variantAssets !== [] ? $variantAssets : array_map(intval(...), $item->asset_ids ?? []);

        $media = $this->media($item, $assetIds);
        $cover = $coverId === null ? null : $this->media($item, [$coverId], 'cover_asset_id')[0];
        $problems = $this->capabilities->problems($account, $text, $media, $postTitle, $cover);

        if ($problems !== []) {
            throw ValidationException::withMessages(['content' => implode(' ', $problems)]);
        }

        return DB::transaction(function () use ($item, $account, $at, $body, $title, $hashtags, $variantAssets, $coverId, $link, $text, $postTitle, $assetIds, $media, $actor): Publication {
            SocialAccount::query()->lockForUpdate()->findOrFail($account->getKey());

            $alreadyThere = Publication::query()
                ->where('content_item_id', $item->getKey())
                ->where('social_account_id', $account->getKey())
                ->where('content_version', $item->current_version)
                ->whereIn('status', PublicationStatus::live())
                ->exists();

            if ($alreadyThere) {
                throw ValidationException::withMessages(['social_account_id' => "This version is already scheduled or published on \"{$account->name}\"."]);
            }

            $this->checkDailyLimit($account, $at);

            ContentVariant::query()->updateOrCreate(
                ['content_item_id' => $item->getKey(), 'social_account_id' => $account->getKey()],
                [
                    'organization_id' => $item->organization_id,
                    'body' => $body,
                    'title' => $title,
                    'hashtags' => $hashtags === [] ? null : $hashtags,
                    'asset_ids' => $variantAssets === [] ? null : $variantAssets,
                    'cover_asset_id' => $coverId,
                    'link_url' => $link,
                ],
            );

            $publication = Publication::query()->create([
                'workspace_id' => $item->workspace_id,
                'content_item_id' => $item->getKey(),
                'social_account_id' => $account->getKey(),
                'content_version' => $item->current_version,
                'mode' => $this->capabilities->canAutomate($account, $text, $link, $media) ? PublicationMode::Automatic : PublicationMode::Manual,
                'status' => PublicationStatus::Scheduled,
                'scheduled_for' => $at,
                'payload' => [
                    'text' => $text,
                    'asset_ids' => $assetIds,
                    'link_url' => $link,
                    ...array_filter(['title' => $postTitle, 'hashtags' => $hashtags === [] ? null : $hashtags, 'cover_asset_id' => $coverId], fn (mixed $value): bool => $value !== null),
                ],
                'idempotency_key' => (string) Str::uuid(),
                'created_by_user_id' => $actor->getKey(),
            ]);

            $this->audit->log('publication.scheduled', "\"{$item->title}\" scheduled on {$account->name} for {$at->format('d M Y H:i')}", $publication, [
                'social_account_id' => $account->getKey(),
                'mode' => $publication->mode->value,
                'adapted' => $body !== null || $title !== null || $hashtags !== [] || $variantAssets !== [] || $coverId !== null || $link !== null,
            ], $actor);

            return $publication;
        });
    }

    /**
     * Schedule several approved content items to the same accounts, the
     * first at `$first` and each next one `$gapMinutes` later; all or none.
     *
     * @param  iterable<ContentItem>  $items
     * @param  iterable<SocialAccount>  $accounts
     * @return int the posts scheduled
     */
    public function scheduleMany(iterable $items, iterable $accounts, CarbonInterface $first, int $gapMinutes, User $actor): int
    {
        if ($gapMinutes < 0 || $gapMinutes > 31 * 1440) {
            throw ValidationException::withMessages(['gap' => 'Leave between 0 minutes and 31 days between posts.']);
        }

        return DB::transaction(function () use ($items, $accounts, $first, $gapMinutes, $actor): int {
            $scheduled = 0;
            $position = 0;

            foreach ($items as $item) {
                $at = CarbonImmutable::instance($first)->addMinutes($position * $gapMinutes);

                foreach ($accounts as $account) {
                    try {
                        $this->schedule($item, $account, $at, [], $actor);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages(['content' => '"'.$item->title.'" on '.$account->name.': '.collect($exception->errors())->flatten()->implode(' ')]);
                    }

                    $scheduled++;
                }

                $position++;
            }

            return $scheduled;
        });
    }

    /**
     * Move a post that has not gone out yet. It keeps its idempotency key,
     * so whatever happens it is sent once, and the daily limit of the new
     * day holds.
     */
    public function reschedule(Publication $publication, CarbonInterface $at, User $actor): Publication
    {
        if ($at->lt(now()->subMinutes(5))) {
            throw ValidationException::withMessages(['scheduled_for' => 'Choose a time from now on.']);
        }

        return DB::transaction(function () use ($publication, $at, $actor): Publication {
            $locked = Publication::query()->lockForUpdate()->findOrFail($publication->getKey());

            if ($locked->status !== PublicationStatus::Scheduled) {
                throw ValidationException::withMessages(['scheduled_for' => 'Only a post that has not gone out can move; this one is '.mb_lcfirst($locked->status->getLabel()).'.']);
            }

            $account = SocialAccount::query()->lockForUpdate()->findOrFail($locked->social_account_id);
            $this->checkDailyLimit($account, $at, $locked->getKey());
            $from = $locked->scheduled_for;

            $locked->forceFill(['scheduled_for' => $at])->save();
            $publication->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('publication.rescheduled', "Post to {$account->name} moved to {$at->format('d M Y H:i')}", $locked, [
                'from' => $from?->toIso8601String(),
                'to' => CarbonImmutable::instance($at)->toIso8601String(),
            ], $actor);

            return $publication;
        });
    }

    /**
     * Hashtags as typed (a list, or words separated by spaces or commas),
     * without "#", each once.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function hashtags(mixed $value): array
    {
        $tags = is_array($value) ? $value : preg_split('/[\s,]+/u', (string) $value);
        $clean = [];

        foreach ($tags as $tag) {
            $tag = ltrim(trim((string) $tag), '#');

            if ($tag === '') {
                continue;
            }

            if (preg_match('/^[\p{L}\p{N}_]{1,100}$/u', $tag) !== 1) {
                throw ValidationException::withMessages(['hashtags' => "\"#{$tag}\" is not a hashtag: use letters, numbers and underscores."]);
            }

            $clean[mb_strtolower($tag)] ??= $tag;
        }

        if (count($clean) > self::MaxHashtags) {
            throw ValidationException::withMessages(['hashtags' => 'Use at most '.self::MaxHashtags.' hashtags.']);
        }

        return array_values($clean);
    }

    /**
     * The copy with the hashtags on a line of their own at the end.
     *
     * @param  list<string>  $hashtags
     */
    public static function withHashtags(string $text, array $hashtags): string
    {
        $tags = implode(' ', array_map(fn (string $tag): string => '#'.$tag, $hashtags));

        return trim(rtrim($text)."\n\n".$tags);
    }

    /**
     * @throws ValidationException
     */
    private function checkDailyLimit(SocialAccount $account, CarbonInterface $at, ?int $except = null): void
    {
        $limit = $this->capabilities->for($account)['daily_limit'];
        $localDay = CarbonImmutable::instance($at)->setTimezone(TenantContext::organization()?->timezone ?? (string) config('app.timezone'));

        if ($limit !== null && Publication::query()
            ->where('social_account_id', $account->getKey())
            ->whereIn('status', PublicationStatus::live())
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->whereBetween('scheduled_for', [$localDay->startOfDay()->utc(), $localDay->endOfDay()->utc()])
            ->count() >= $limit) {
            throw ValidationException::withMessages(['scheduled_for' => "\"{$account->name}\" already has {$limit} posts that day, its daily limit."]);
        }
    }

    /**
     * The clean current files of this client's usable assets, in order.
     *
     * @param  list<int>  $assetIds
     * @return list<AssetVersion>
     */
    private function media(ContentItem $item, array $assetIds, string $field = 'asset_ids'): array
    {
        if ($assetIds === []) {
            return [];
        }

        $assets = Asset::query()->with('currentVersion')->whereKey($assetIds)->where('workspace_id', $item->workspace_id)->usable()->get()->keyBy('id');

        if ($assets->count() !== count($assetIds)) {
            throw ValidationException::withMessages([$field => 'Use only this client\'s assets that passed the malware scan and whose usage rights have not expired.']);
        }

        return array_values(array_map(fn (int $id): AssetVersion => $assets[$id]->currentVersion, $assetIds));
    }
}
