<?php

namespace App\Services\Clients;

use App\Enums\AlertSeverity;
use App\Enums\ClientDocumentStatus;
use App\Models\ClientDocument;
use App\Services\Monitoring\AlertManager;

/**
 * Daily check of the current organization's signed documents: raises one
 * renewal alert per document when it enters its notice period (or is
 * found already past its expiry), then marks expired documents as expired.
 */
class ClientRenewalMonitor
{
    public function __construct(private AlertManager $alerts) {}

    /**
     * @return array{alerted: int, expired: int}
     */
    public function run(): array
    {
        $alerted = 0;
        $longestNotice = max(
            (int) config('fynnhub.clients.renewal_notice_days'),
            (int) ClientDocument::query()->max('renewal_notice_days'),
        );

        ClientDocument::query()
            ->with('workspace', 'prospect')
            ->where('status', ClientDocumentStatus::Signed)
            ->whereNull('renewal_alerted_at')
            ->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', today()->addDays($longestNotice))
            ->orderBy('id')
            ->each(function (ClientDocument $document) use (&$alerted): void {
                if ($document->expires_on->gt(today()->addDays($document->noticeDays()))) {
                    return;
                }

                $this->alert($document);
                $document->forceFill(['renewal_alerted_at' => now()])->save();
                $alerted++;
            });

        $expired = 0;

        ClientDocument::query()
            ->where('status', ClientDocumentStatus::Signed)
            ->whereNotNull('expires_on')
            ->whereDate('expires_on', '<', today())
            ->orderBy('id')
            ->each(function (ClientDocument $document) use (&$expired): void {
                $document->update(['status' => ClientDocumentStatus::Expired]);
                $expired++;
            });

        return ['alerted' => $alerted, 'expired' => $expired];
    }

    private function alert(ClientDocument $document): void
    {
        $owner = $document->workspace?->name ?? $document->prospect?->company_name ?? 'a client';
        $when = $document->expires_on->isPast() ? 'expired on' : 'expires on';

        $this->alerts->raise(
            ClientDocumentStore::renewalAlertKey($document),
            AlertSeverity::Warning,
            "{$document->type->getLabel()} \"{$document->title}\" for {$owner} {$when} {$document->expires_on->format('d M Y')}",
            'Renew it, or record the replacement document, before it lapses.',
            context: ['client_document_id' => $document->getKey(), 'workspace_id' => $document->workspace_id],
        );
    }
}
