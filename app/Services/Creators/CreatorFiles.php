<?php

namespace App\Services\Creators;

use App\Enums\AssetScanStatus;
use App\Enums\CreatorFileKind;
use App\Models\CreatorFile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Content\Scanning\UploadScans;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Keeps creator files and their records together: records a file the
 * panel stored on the private creator files disk with its size, type and
 * checksum, holds it back until its malware scan passes, serves it only
 * through an audited download, and deletes the file with the record.
 */
class CreatorFiles
{
    /**
     * Drafts: images, videos, PDFs, Word and PowerPoint files, plain text.
     *
     * @var list<string>
     */
    public const array DraftTypes = [
        'image/png', 'image/jpeg', 'image/webp', 'image/gif', 'video/mp4', 'video/quicktime', 'video/webm', 'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'text/plain',
    ];

    /**
     * Brief attachments: documents, spreadsheets, presentations, images.
     *
     * @var list<string>
     */
    public const array BriefTypes = [
        'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'image/png', 'image/jpeg', 'image/webp', 'text/plain',
    ];

    /**
     * Audience evidence: screenshots or a PDF export of insights.
     *
     * @var list<string>
     */
    public const array EvidenceTypes = ['image/png', 'image/jpeg', 'image/webp', 'application/pdf'];

    public function __construct(private AuditLogger $audit, private UploadScans $scans) {}

    public static function disk(): string
    {
        return (string) config('fynnhub.creators.files_disk');
    }

    /**
     * Where the panel stores an upload of the given kind for the current
     * organisation.
     */
    public static function directory(CreatorFileKind $kind): string
    {
        return config('fynnhub.creators.files_directory').'/'.TenantContext::id().'/'.$kind->value;
    }

    /**
     * Run an operation on an uploaded file, deleting the file when a rule
     * refuses it, so refused uploads leave nothing behind.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public function withUpload(string $path, Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (ValidationException $exception) {
            Storage::disk(self::disk())->delete($path);

            throw $exception;
        }
    }

    /**
     * Record a file the panel already stored on the creator files disk and
     * queue its malware scan.
     *
     * @param  array<string, mixed>  $owner  workspace_id and the campaign, content or audience report it belongs to
     */
    public function record(CreatorFileKind $kind, array $owner, string $path, string $fileName, ?string $note, User $user, ?int $version = null): CreatorFile
    {
        $storage = Storage::disk(self::disk());

        if (! $storage->exists($path)) {
            throw ValidationException::withMessages(['file' => 'The uploaded file could not be found. Upload it again.']);
        }

        $file = CreatorFile::query()->make([
            ...$owner,
            'kind' => $kind,
            'version' => $version,
            'disk' => self::disk(),
            'path' => $path,
            'file_name' => mb_substr($fileName, 0, 255),
            'mime_type' => $storage->mimeType($path) ?: null,
            'size' => (int) $storage->size($path),
            'sha256' => $this->checksum($path),
            'note' => filled($note) ? mb_substr(trim($note), 0, 1000) : null,
            'uploaded_by_user_id' => $user->getKey(),
        ]);
        $file->fillScan(AssetScanStatus::Pending);
        $file->save();

        $this->scans->queue($file);

        return $file;
    }

    /**
     * The file's SHA-256, read as a stream so large videos and S3 disks
     * work alike.
     */
    private function checksum(string $path): string
    {
        $stream = Storage::disk(self::disk())->readStream($path);
        $context = hash_init('sha256');

        try {
            hash_update_stream($context, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return hash_final($context);
    }

    /**
     * @throws ValidationException when the file has not passed its malware scan
     */
    public function download(CreatorFile $file, User $user): StreamedResponse
    {
        $this->scans->ensureUsable($file);

        $this->audit->log('creator_file.downloaded', $file->scannedFileLabel().' downloaded', $file, user: $user);

        return Storage::disk($file->disk)->download($file->path, $file->file_name);
    }

    /**
     * Whether a file has passed its malware scan (or unscanned files are
     * allowed).
     */
    public function isUsable(CreatorFile $file): bool
    {
        return $file->scanStatus()->isUsable();
    }

    public function delete(CreatorFile $file, User $actor): void
    {
        $file->delete();
        Storage::disk($file->disk)->delete($file->path);

        $this->audit->log('creator_file.deleted', $file->scannedFileLabel().' deleted', $file, user: $actor);
    }
}
