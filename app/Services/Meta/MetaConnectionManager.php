<?php

namespace App\Services\Meta;

use App\Enums\AlertSeverity;
use App\Enums\InboundChannel;
use App\Enums\Integration;
use App\Enums\MetaConnectionStatus;
use App\Jobs\FetchMetaLead;
use App\Models\MetaConnection;
use App\Models\MetaLeadForm;
use App\Models\MetaPage;
use App\Services\Intake\InboundRecorder;
use App\Services\Monitoring\AlertManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Administration of Meta connections: token health, Page discovery, form
 * sync, webhook subscription and historical backfill.
 */
class MetaConnectionManager
{
    /**
     * Permissions FynnHub needs on the token.
     *
     * @var list<string>
     */
    public const array RequiredScopes = ['leads_retrieval', 'pages_manage_metadata', 'pages_show_list', 'pages_read_engagement', 'ads_read'];

    public function __construct(
        private MetaGraphClient $graph,
        private AlertManager $alerts,
        private InboundRecorder $inbox,
    ) {}

    /**
     * Check the token with debug_token and update the connection's status.
     */
    public function checkToken(MetaConnection $connection): MetaConnectionStatus
    {
        $response = $this->graph->debugToken($connection->access_token);
        $data = (array) $response->get('data', []);

        if (! $response->successful() || ($data['is_valid'] ?? false) !== true) {
            $error = $response->error ?? (string) data_get($data, 'error.message', 'Token is not valid.');

            $connection->forceFill(['status' => MetaConnectionStatus::Invalid, 'last_error' => Str::limit($error, 1000), 'last_checked_at' => now()])->save();
            $this->alerts->raise('meta.token_invalid.'.$connection->getKey(), AlertSeverity::Critical, 'Meta token for "'.$connection->name.'" is not valid', $error, Integration::Meta);

            return MetaConnectionStatus::Invalid;
        }

        $expiresAt = ($data['expires_at'] ?? 0) > 0 ? CarbonImmutable::createFromTimestamp($data['expires_at']) : null;
        $dataAccessExpiresAt = ($data['data_access_expires_at'] ?? 0) > 0 ? CarbonImmutable::createFromTimestamp($data['data_access_expires_at']) : null;
        $scopes = array_values((array) ($data['scopes'] ?? []));
        $missing = array_values(array_diff(self::RequiredScopes, $scopes));
        $warningAt = now()->addDays((int) config('fynnhub.meta.token_warning_days'));
        $expiring = ($expiresAt !== null && $expiresAt->lt($warningAt)) || ($dataAccessExpiresAt !== null && $dataAccessExpiresAt->lt($warningAt));

        $status = $expiring ? MetaConnectionStatus::Expiring : MetaConnectionStatus::Active;

        $connection->forceFill([
            'status' => $status,
            'token_expires_at' => $expiresAt,
            'data_access_expires_at' => $dataAccessExpiresAt,
            'scopes' => $scopes,
            'last_error' => $missing === [] ? null : 'Missing permissions: '.implode(', ', $missing),
            'last_checked_at' => now(),
        ])->save();

        $this->alerts->resolve('meta.token_invalid.'.$connection->getKey(), 'Token valid again.');

        if ($expiring) {
            $this->alerts->raise('meta.token_expiring.'.$connection->getKey(), AlertSeverity::Warning, 'Meta token for "'.$connection->name.'" expires soon', 'Expires '.($expiresAt ?? $dataAccessExpiresAt)?->toDayDateTimeString().'. Reauthorise the connection.', Integration::Meta);
        } else {
            $this->alerts->resolve('meta.token_expiring.'.$connection->getKey());
        }

        if ($missing !== []) {
            $this->alerts->raise('meta.missing_scopes.'.$connection->getKey(), AlertSeverity::Warning, 'Meta token for "'.$connection->name.'" lacks permissions', implode(', ', $missing), Integration::Meta);
        } else {
            $this->alerts->resolve('meta.missing_scopes.'.$connection->getKey());
        }

        return $status;
    }

    /**
     * Create or update the Pages the connection's token can manage. Returns
     * the number of Pages found.
     */
    public function discoverPages(MetaConnection $connection): int
    {
        $response = $this->graph->pages($connection->access_token);

        if (! $response->successful()) {
            throw new \RuntimeException($response->error ?? 'Could not list Pages.');
        }

        $pages = (array) $response->get('data', []);

        foreach ($pages as $page) {
            MetaPage::query()->updateOrCreate(['page_id' => (string) $page['id']], [
                'meta_connection_id' => $connection->getKey(),
                'name' => (string) ($page['name'] ?? $page['id']),
                'page_access_token' => $page['access_token'] ?? null,
                'instagram_account_id' => data_get($page, 'instagram_business_account.id'),
                'instagram_username' => data_get($page, 'instagram_business_account.username'),
            ]);
        }

        return count($pages);
    }

    /**
     * Create or update the Page's Instant Forms. Returns the number found.
     */
    public function syncForms(MetaPage $page): int
    {
        $response = $this->graph->forms($page->page_id, (string) $page->graphToken());

        if (! $response->successful()) {
            throw new \RuntimeException($response->error ?? 'Could not list forms.');
        }

        $forms = (array) $response->get('data', []);

        foreach ($forms as $form) {
            MetaLeadForm::query()->updateOrCreate(['form_id' => (string) $form['id']], [
                'meta_page_id' => $page->getKey(),
                'name' => (string) ($form['name'] ?? $form['id']),
                'status' => $form['status'] ?? null,
                'locale' => $form['locale'] ?? null,
                'questions' => $form['questions'] ?? null,
                'last_synced_at' => now(),
            ]);
        }

        return count($forms);
    }

    public function subscribe(MetaPage $page): void
    {
        $response = $this->graph->subscribePage($page->page_id, (string) $page->graphToken());

        if (! $response->successful() || $response->get('success') !== true) {
            throw new \RuntimeException($response->error ?? 'Meta did not confirm the subscription.');
        }

        $page->forceFill(['subscribed_at' => now()])->save();
    }

    /**
     * Queue retrieval of the form's leads created in the last `$days` days
     * (Meta keeps leads for 90 days). Leads already received are skipped by
     * leadgen_id. Returns the number of leads queued.
     */
    public function backfill(MetaLeadForm $form, int $days): int
    {
        $form->loadMissing('page');
        $since = now()->subDays(min($days, 90))->getTimestamp();
        $queued = 0;
        $after = null;

        do {
            $response = $this->graph->formLeads($form->form_id, (string) $form->page->graphToken(), $since, $after);

            if (! $response->successful()) {
                throw new \RuntimeException($response->error ?? 'Could not list leads.');
            }

            foreach ((array) $response->get('data', []) as $lead) {
                $message = $this->inbox->recordPayload(InboundChannel::MetaLead, [
                    'leadgen_id' => (string) $lead['id'],
                    'page_id' => $form->page->page_id,
                    'form_id' => $form->form_id,
                    'created_time' => $lead['created_time'] ?? null,
                    'backfill' => true,
                ], (string) $lead['id'], 'leadgen.backfill');

                if ($message->wasRecentlyCreated) {
                    FetchMetaLead::dispatch($message->getKey());
                    $queued++;
                }
            }

            $after = $response->get('paging.next') !== null ? $response->get('paging.cursors.after') : null;
        } while ($after !== null);

        return $queued;
    }
}
