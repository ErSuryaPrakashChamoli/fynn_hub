<?php

namespace App\Services\Meta;

use App\Enums\AlertSeverity;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Enums\MetaConnectionStatus;
use App\Models\InboundMessage;
use App\Models\MetaLeadForm;
use App\Models\MetaPage;
use App\Services\Intake\LeadIntake;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Fetches the full lead behind a Meta webhook notification (the webhook
 * only carries IDs) and runs it through intake.
 *
 * Temporary failures throw, so the job retries; permanent ones (unknown
 * Page, lead not found, missing permission) mark the message rejected and
 * raise an alert. An invalid token marks the connection invalid and throws:
 * once the token is replaced, a replay recovers the lead.
 */
class MetaLeadFetcher
{
    public function __construct(
        private MetaGraphClient $graph,
        private MetaLeadMapper $mapper,
        private LeadIntake $intake,
        private AlertManager $alerts,
    ) {}

    /**
     * Fetch and ingest one lead. The Page decides the organization: the
     * work runs inside the Page's tenant, and a message already owned by a
     * different organization than the Page's is refused. A suspended
     * organization takes no leads in, as with every other source.
     */
    public function fetch(InboundMessage $message): void
    {
        $notification = $message->decodedBody() ?? [];
        $page = MetaPage::query()->withoutGlobalScopes()->with('connection')->where('page_id', (string) ($notification['page_id'] ?? ''))->first();

        if ($page === null || ! $page->is_active || ($message->organization_id !== null && $message->organization_id !== $page->organization_id)) {
            $this->reject($message, 'Page '.($notification['page_id'] ?? '?').' is not connected or not active in FLI.');
            TenantContext::run(null, fn () => $this->alerts->raise('meta.page_not_connected', AlertSeverity::Warning, 'Meta sent leads for a Page no organization manages', 'Page '.($notification['page_id'] ?? '?'), Integration::Meta));

            return;
        }

        if ($message->organization_id === null) {
            $message->forceFill(['organization_id' => $page->organization_id])->save();
        }

        if ($page->organization?->isActive() !== true) {
            $this->reject($message, 'The organization is suspended. Replay this message once it is active again.');

            return;
        }

        TenantContext::run($page->organization_id, fn () => $this->fetchForPage($message, $page, $notification));
    }

    /**
     * @param  array<string, mixed>  $notification
     */
    private function fetchForPage(InboundMessage $message, MetaPage $page, array $notification): void
    {
        $leadgenId = (string) ($notification['leadgen_id'] ?? $message->external_id);

        $token = $page->graphToken();

        if ($token === null) {
            throw new RuntimeException('No Meta token for Page '.$page->page_id.'.');
        }

        $form = $this->form($page, $notification);
        $response = $this->graph->lead($leadgenId, $token);

        if (! $response->successful()) {
            $this->handleError($message, $page, $response->status, MetaGraphClient::errorCode($response), (string) $response->error);

            return;
        }

        $result = $this->intake->ingest($this->mapper->toIncomingLead($response->json ?? [], $page, $form), $message);

        $message->forceFill([
            'status' => InboundStatus::Processed,
            'status_reason' => $result->isDuplicate() ? 'Linked to existing lead '.$result->lead->reference : 'Created lead '.$result->lead->reference,
            'lead_source_id' => $result->lead->lead_source_id,
            'processed_at' => now(),
        ])->save();

        $page->forceFill(['last_lead_at' => now()])->saveQuietly();
        $form?->forceFill(['last_lead_at' => now()])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $notification
     */
    private function form(MetaPage $page, array $notification): ?MetaLeadForm
    {
        $formId = isset($notification['form_id']) ? (string) $notification['form_id'] : null;

        if ($formId === null) {
            return null;
        }

        return MetaLeadForm::query()->firstOrCreate(
            ['form_id' => $formId],
            ['meta_page_id' => $page->getKey(), 'name' => 'Form '.$formId, 'is_active' => true],
        );
    }

    private function handleError(InboundMessage $message, MetaPage $page, ?int $status, ?int $code, string $error): void
    {
        if ($code === 190) {
            $page->connection?->forceFill(['status' => MetaConnectionStatus::Invalid, 'last_error' => Str::limit($error, 1000), 'last_checked_at' => now()])->save();
            $this->alerts->raise('meta.token_invalid', AlertSeverity::Critical, 'A Meta access token is invalid or expired', $error, Integration::Meta, ['page' => $page->page_id]);

            throw new RuntimeException('Meta token invalid: '.$error);
        }

        if ($status === null || $status >= 500 || $status === 429 || in_array($code, [1, 2, 4, 17, 32, 613], true)) {
            throw new RuntimeException('Temporary Meta error: '.$error);
        }

        $this->reject($message, $error);
        $this->alerts->raise('meta.lead_fetch_rejected', AlertSeverity::Warning, 'Meta refused to return a lead', $error, Integration::Meta, ['page' => $page->page_id]);
    }

    private function reject(InboundMessage $message, string $reason): void
    {
        $message->forceFill(['status' => InboundStatus::Rejected, 'status_reason' => Str::limit($reason, 1000), 'processed_at' => now()])->save();
    }
}
