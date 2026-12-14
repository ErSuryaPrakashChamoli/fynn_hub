<?php

namespace App\Services\Social;

use App\Enums\AlertSeverity;
use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Models\MetaPage;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Meta\MetaGraphClient;
use App\Services\Monitoring\AlertManager;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Registers social accounts and checks that automatic ones can still post:
 * the Page or Instagram account answers, the token is valid and carries
 * the publishing permissions. An account that cannot post needs attention
 * and raises an alert until it is fixed.
 */
class SocialAccountManager
{
    /**
     * Permissions a Meta token needs to publish, per platform.
     *
     * @var array<string, list<string>>
     */
    public const array RequiredScopes = [
        'facebook' => ['pages_manage_posts', 'pages_read_engagement'],
        'instagram' => ['instagram_basic', 'instagram_content_publish'],
    ];

    public function __construct(
        private MetaGraphClient $graph,
        private SocialCapabilities $capabilities,
        private AuditLogger $audit,
        private AlertManager $alerts,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): SocialAccount
    {
        $platform = $data['platform'] instanceof SocialPlatform ? $data['platform'] : SocialPlatform::from((string) $data['platform']);
        $publisher = ($data['publisher'] ?? null) instanceof PublisherKind ? $data['publisher'] : PublisherKind::from((string) ($data['publisher'] ?? PublisherKind::Manual->value));
        $page = null;

        if ($publisher === PublisherKind::MetaGraph) {
            if (! $platform->isMeta()) {
                throw ValidationException::withMessages(['publisher' => 'Only Facebook and Instagram can be posted to automatically for now.']);
            }

            $page = MetaPage::query()->whereKey($data['meta_page_id'] ?? null)->where('workspace_id', $data['workspace_id'] ?? null)->first();

            if ($page === null) {
                throw ValidationException::withMessages(['meta_page_id' => 'Choose a connected Meta Page of this client.']);
            }

            if ($platform === SocialPlatform::Instagram && blank($page->instagram_account_id)) {
                throw ValidationException::withMessages(['meta_page_id' => 'This Page has no linked Instagram professional account.']);
            }
        }

        $account = SocialAccount::query()->create([
            ...Arr::only($data, ['workspace_id', 'name', 'handle', 'daily_limit']),
            'platform' => $platform,
            'publisher' => $publisher,
            'meta_page_id' => $page?->getKey(),
            'external_id' => match (true) {
                $page !== null && $platform === SocialPlatform::Instagram => $page->instagram_account_id,
                $page !== null => $page->page_id,
                default => $data['external_id'] ?? null,
            },
            'status' => SocialAccountStatus::Active,
            'created_by_user_id' => $actor->getKey(),
        ]);

        $this->check($account);

        return $account->refresh();
    }

    /**
     * Refresh the account's capability profile and, for automatic
     * accounts, whether its access still works.
     */
    public function check(SocialAccount $account): SocialAccountStatus
    {
        if ($account->status === SocialAccountStatus::Disabled) {
            return $account->status;
        }

        [$status, $error, $scopes, $expiresAt] = $account->publisher === PublisherKind::MetaGraph
            ? $this->checkMeta($account)
            : [SocialAccountStatus::Active, null, null, null];

        $account->forceFill([
            'status' => $status,
            'last_error' => $error,
            'scopes' => $scopes ?? $account->scopes,
            'token_expires_at' => $expiresAt ?? $account->token_expires_at,
            'capabilities' => $this->capabilities->for($account),
            'last_checked_at' => now(),
        ])->save();

        if ($status === SocialAccountStatus::NeedsAttention) {
            $this->alerts->raise(self::alertKey($account), AlertSeverity::Warning, "Social account \"{$account->name}\" cannot post", (string) $error, context: ['social_account_id' => $account->getKey()]);
        } else {
            $this->alerts->resolve(self::alertKey($account), 'Account works again');
        }

        return $status;
    }

    public function disable(SocialAccount $account, User $actor): void
    {
        $account->forceFill(['status' => SocialAccountStatus::Disabled])->save();
        $this->alerts->resolve(self::alertKey($account), 'Account disabled');
        $this->audit->log('social_account.disabled', "Social account \"{$account->name}\" disabled", $account, user: $actor);
    }

    public function enable(SocialAccount $account, User $actor): void
    {
        $account->forceFill(['status' => SocialAccountStatus::Active])->save();
        $this->audit->log('social_account.enabled', "Social account \"{$account->name}\" enabled", $account, user: $actor);
        $this->check($account);
    }

    /**
     * Mark an automatic account as unable to post after a publishing error.
     */
    public function flag(SocialAccount $account, string $error): void
    {
        $account->forceFill(['status' => SocialAccountStatus::NeedsAttention, 'last_error' => mb_substr($error, 0, 1000)])->save();
        $this->alerts->raise(self::alertKey($account), AlertSeverity::Warning, "Social account \"{$account->name}\" cannot post", $error, context: ['social_account_id' => $account->getKey()]);
    }

    public static function alertKey(SocialAccount $account): string
    {
        return 'social_account.'.$account->getKey();
    }

    /**
     * @return array{0: SocialAccountStatus, 1: ?string, 2: ?list<string>, 3: ?CarbonInterface}
     */
    private function checkMeta(SocialAccount $account): array
    {
        $page = $account->metaPage;
        $token = $page?->graphToken();

        if ($page === null || blank($token)) {
            return [SocialAccountStatus::NeedsAttention, 'The Meta Page of this account is not connected any more.', null, null];
        }

        $node = $account->platform === SocialPlatform::Instagram
            ? $this->graph->node((string) $page->instagram_account_id, 'id,username', (string) $token, 'instagram_account')
            : $this->graph->node($page->page_id, 'id,name', (string) $token, 'page');

        if (! $node->successful()) {
            return [SocialAccountStatus::NeedsAttention, $node->error ?? 'Meta did not answer.', null, null];
        }

        $debug = $this->graph->debugToken((string) $token);
        $scopes = $debug->successful() ? array_values(array_map('strval', (array) $debug->get('data.scopes', []))) : null;
        $expires = $debug->get('data.expires_at');
        $expiresAt = is_numeric($expires) && (int) $expires > 0 ? now()->setTimestamp((int) $expires) : null;

        if ($debug->successful() && $debug->get('data.is_valid') === false) {
            return [SocialAccountStatus::NeedsAttention, 'The Meta token is no longer valid: reconnect Meta.', $scopes, $expiresAt];
        }

        $missing = $scopes === null ? [] : array_values(array_diff(self::RequiredScopes[$account->platform->value] ?? [], $scopes));

        if ($missing !== []) {
            return [SocialAccountStatus::NeedsAttention, 'The Meta token is missing permissions: '.implode(', ', $missing).'.', $scopes, $expiresAt];
        }

        return [SocialAccountStatus::Active, null, $scopes, $expiresAt];
    }
}
