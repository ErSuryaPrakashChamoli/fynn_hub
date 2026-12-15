<?php

namespace App\Services\Clients;

use App\Enums\AssetScanStatus;
use App\Models\ClientDocument;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Content\Scanning\UploadScans;
use App\Services\Monitoring\AlertManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Keeps client document records and their files together: records an
 * uploaded file with its size, type and checksum, holds it back until its
 * malware scan passes, serves it only through an audited download, and
 * deletes the file with the record.
 */
class ClientDocumentStore
{
    public function __construct(private AuditLogger $audit, private AlertManager $alerts, private UploadScans $scans) {}

    /**
     * Record a file the panel has already stored on the documents disk.
     *
     * @param  array<string, mixed>  $attributes  Document fields (type, title, status, workspace_id or prospect_id, dates...).
     */
    public function record(array $attributes, string $path, string $fileName, User $user): ClientDocument
    {
        $disk = (string) config('fynnhub.clients.documents_disk');
        $storage = Storage::disk($disk);

        if (blank($attributes['workspace_id'] ?? null) && blank($attributes['prospect_id'] ?? null)) {
            $storage->delete($path);

            throw ValidationException::withMessages(['workspace_id' => 'A document belongs to a client or a prospect.']);
        }

        if (! $storage->exists($path)) {
            throw ValidationException::withMessages(['file' => 'The uploaded file could not be found. Upload it again.']);
        }

        $document = ClientDocument::query()->make([
            ...$attributes,
            'disk' => $disk,
            'path' => $path,
            'file_name' => mb_substr($fileName, 0, 255),
            'mime_type' => $storage->mimeType($path) ?: null,
            'size' => (int) $storage->size($path),
            'sha256' => hash('sha256', (string) $storage->get($path)),
            'uploaded_by_user_id' => $user->getKey(),
        ]);
        $document->fillScan(AssetScanStatus::Pending);
        $document->save();

        $this->scans->queue($document);

        return $document;
    }

    /**
     * Change a document's details. A new expiry date re-arms its renewal
     * reminder and clears an open renewal alert.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(ClientDocument $document, array $attributes): ClientDocument
    {
        $document->fill($attributes);

        if ($document->isDirty('expires_on') || $document->isDirty('renewal_notice_days')) {
            $document->renewal_alerted_at = null;
            $this->alerts->resolve(self::renewalAlertKey($document), 'Expiry date changed');
        }

        $document->save();

        return $document;
    }

    /**
     * @throws ValidationException when the file has not passed its malware scan
     */
    public function download(ClientDocument $document, User $user): StreamedResponse
    {
        $this->scans->ensureUsable($document);

        $this->audit->log('client_document.downloaded', "Document \"{$document->title}\" downloaded", $document, user: $user);

        return Storage::disk($document->disk)->download($document->path, $document->file_name);
    }

    public function delete(ClientDocument $document): void
    {
        DB::transaction(function () use ($document): void {
            $document->delete();
            $this->alerts->resolve(self::renewalAlertKey($document), 'Document deleted');
        });

        Storage::disk($document->disk)->delete($document->path);
    }

    public static function renewalAlertKey(ClientDocument $document): string
    {
        return 'client_document.renewal.'.$document->getKey();
    }
}
