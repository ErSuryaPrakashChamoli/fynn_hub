<?php

namespace App\Services\Security;

use App\Enums\ApiClientKind;
use App\Models\ApiClient;
use App\Models\ApiClientSecret;
use App\Models\LeadSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Issues, rotates and revokes machine-client credentials. API keys are
 * stored as SHA-256 hashes; signing secrets are stored encrypted (FynnHub
 * needs them to verify signatures). A kind that cannot sign requests
 * (Google Ads) gets a key only. Rotation keeps the previous secret valid
 * for a grace period so the other system can switch without downtime.
 */
class ApiClientIssuer
{
    public const int RotationGraceDays = 7;

    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  list<string>  $allowedIps
     * @param  Workspace|null  $workspace  the only client the key may act for, e.g. whose own LMS it is
     */
    public function issue(string $name, ApiClientKind $kind, ?LeadSource $source = null, bool $requireSignature = true, array $allowedIps = [], ?User $createdBy = null, ?Workspace $workspace = null): IssuedCredentials
    {
        $plainKey = $this->newKey();
        $plainSecret = $kind->signsRequests() ? $this->newSecret() : null;
        $requireSignature = $requireSignature && $kind->signsRequests();

        $client = DB::transaction(function () use ($name, $kind, $source, $requireSignature, $allowedIps, $createdBy, $workspace, $plainKey, $plainSecret): ApiClient {
            $client = ApiClient::query()->create([
                'workspace_id' => $workspace?->getKey(),
                'name' => $name,
                'kind' => $kind,
                'lead_source_id' => $source?->getKey(),
                'key_prefix' => substr($plainKey, 0, 10),
                'key_hash' => ApiClient::hashKey($plainKey),
                'require_signature' => $requireSignature,
                'allowed_ips' => array_values(array_filter($allowedIps)) ?: null,
                'is_active' => true,
                'created_by' => $createdBy?->getKey(),
            ]);

            if ($plainSecret !== null) {
                $this->storeSecret($client, $plainSecret);
            }

            return $client;
        });

        return new IssuedCredentials($client->load('secrets'), $plainKey, $plainSecret);
    }

    /**
     * Replace the API key. The old key stops working immediately.
     */
    public function rotateKey(ApiClient $client, ?User $user = null): IssuedCredentials
    {
        $plainKey = $this->newKey();

        $client->forceFill(['key_prefix' => substr($plainKey, 0, 10), 'key_hash' => ApiClient::hashKey($plainKey)])->saveQuietly();

        $this->audit->log('api_client.key_rotated', 'Rotated the API key of "'.$client->name.'"', $client, user: $user);

        return new IssuedCredentials($client, $plainKey, null);
    }

    /**
     * Add a new signing secret; earlier secrets expire after the grace period.
     */
    public function rotateSecret(ApiClient $client, ?User $user = null): IssuedCredentials
    {
        if (! $client->kind->signsRequests()) {
            throw new LogicException("A {$client->kind->getLabel()} client does not sign requests.");
        }

        $plainSecret = $this->newSecret();

        DB::transaction(function () use ($client, $plainSecret): void {
            $client->secrets()
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()->addDays(self::RotationGraceDays)))
                ->update(['expires_at' => now()->addDays(self::RotationGraceDays)]);

            $this->storeSecret($client, $plainSecret);
        });

        $this->audit->log('api_client.secret_rotated', 'Rotated the signing secret of "'.$client->name.'" (previous secret valid for '.self::RotationGraceDays.' days)', $client, user: $user);

        return new IssuedCredentials($client->load('secrets'), null, $plainSecret);
    }

    public function revoke(ApiClient $client, ?User $user = null): void
    {
        $client->forceFill(['is_active' => false, 'revoked_at' => now()])->saveQuietly();

        $this->audit->log('api_client.revoked', 'Revoked API client "'.$client->name.'"', $client, user: $user);
    }

    private function storeSecret(ApiClient $client, string $plainSecret): ApiClientSecret
    {
        return $client->secrets()->create([
            'secret' => $plainSecret,
            'hint' => substr($plainSecret, -4),
        ]);
    }

    private function newKey(): string
    {
        return config('fynnhub.api.key_prefix').Str::random(40);
    }

    private function newSecret(): string
    {
        return 'fhs_'.Str::random(48);
    }
}
