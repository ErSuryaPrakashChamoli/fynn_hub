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
 * gets its own variant (copy, assets, link; the master's when left empty),
 * checked against the platform's limits before anything is queued. The
 * same approved version goes to an account once; daily limits hold.
 */
class PublicationScheduler
{
    public function __construct(private SocialCapabilities $capabilities, private AuditLogger $audit) {}

    /**
     * @param  array{body?: ?string, asset_ids?: ?list<int|string>, link_url?: ?string}  $variant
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
        $variantAssets = array_values(array_unique(array_map(intval(...), $variant['asset_ids'] ?? [])));
        $link = filled($variant['link_url'] ?? null) ? (string) $variant['link_url'] : null;
        $text = $body ?? (string) $item->body;
        $assetIds = $variantAssets !== [] ? $variantAssets : array_map(intval(...), $item->asset_ids ?? []);

        $media = $this->media($item, $assetIds);
        $problems = $this->capabilities->problems($account, $text, $media);

        if ($problems !== []) {
            throw ValidationException::withMessages(['content' => implode(' ', $problems)]);
        }

        return DB::transaction(function () use ($item, $account, $at, $body, $variantAssets, $link, $text, $assetIds, $media, $actor): Publication {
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

            $limit = $this->capabilities->for($account)['daily_limit'];
            $localDay = CarbonImmutable::instance($at)->setTimezone(TenantContext::organization()?->timezone ?? (string) config('app.timezone'));

            if ($limit !== null && Publication::query()
                ->where('social_account_id', $account->getKey())
                ->whereIn('status', PublicationStatus::live())
                ->whereBetween('scheduled_for', [$localDay->startOfDay()->utc(), $localDay->endOfDay()->utc()])
                ->count() >= $limit) {
                throw ValidationException::withMessages(['scheduled_for' => "\"{$account->name}\" already has {$limit} posts that day, its daily limit."]);
            }

            ContentVariant::query()->updateOrCreate(
                ['content_item_id' => $item->getKey(), 'social_account_id' => $account->getKey()],
                ['organization_id' => $item->organization_id, 'body' => $body, 'asset_ids' => $variantAssets === [] ? null : $variantAssets, 'link_url' => $link],
            );

            $publication = Publication::query()->create([
                'workspace_id' => $item->workspace_id,
                'content_item_id' => $item->getKey(),
                'social_account_id' => $account->getKey(),
                'content_version' => $item->current_version,
                'mode' => $this->capabilities->canAutomate($account, $text, $link, $media) ? PublicationMode::Automatic : PublicationMode::Manual,
                'status' => PublicationStatus::Scheduled,
                'scheduled_for' => $at,
                'payload' => ['text' => $text, 'asset_ids' => $assetIds, 'link_url' => $link],
                'idempotency_key' => (string) Str::uuid(),
                'created_by_user_id' => $actor->getKey(),
            ]);

            $this->audit->log('publication.scheduled', "\"{$item->title}\" scheduled on {$account->name} for {$at->format('d M Y H:i')}", $publication, [
                'social_account_id' => $account->getKey(),
                'mode' => $publication->mode->value,
                'adapted' => $body !== null || $variantAssets !== [] || $link !== null,
            ], $actor);

            return $publication;
        });
    }

    /**
     * The clean current files of this client's usable assets, in order.
     *
     * @param  list<int>  $assetIds
     * @return list<AssetVersion>
     */
    private function media(ContentItem $item, array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }

        $assets = Asset::query()->with('currentVersion')->whereKey($assetIds)->where('workspace_id', $item->workspace_id)->usable()->get()->keyBy('id');

        if ($assets->count() !== count($assetIds)) {
            throw ValidationException::withMessages(['asset_ids' => 'Use only this client\'s assets that passed the malware scan and whose usage rights have not expired.']);
        }

        return array_values(array_map(fn (int $id): AssetVersion => $assets[$id]->currentVersion, $assetIds));
    }
}
