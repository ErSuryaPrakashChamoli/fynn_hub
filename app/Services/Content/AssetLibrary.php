<?php

namespace App\Services\Content;

use App\Enums\AlertSeverity;
use App\Enums\AssetScanStatus;
use App\Enums\AssetType;
use App\Enums\RenditionKind;
use App\Jobs\ScanAssetVersion;
use App\Models\Asset;
use App\Models\AssetRendition;
use App\Models\AssetVersion;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Content\Media\MediaProbe;
use App\Services\Content\Media\VideoProcessor;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Content\Scanning\UploadScans;
use App\Services\Monitoring\AlertManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Keeps the asset library: records uploads as versions with their type,
 * size, checksum and dimensions, quarantines every file until its malware
 * scan passes, probes clean video and audio for duration and codec,
 * has FFmpeg make each clean video's thumbnail, preview and platform
 * versions, promotes clean versions to current, deletes infected files
 * and serves files only through audited downloads or short-lived previews.
 */
class AssetLibrary
{
    /**
     * File types refused whatever their extension says: they could run in
     * a browser or on a computer.
     *
     * @var list<string>
     */
    public const BlockedMimeTypes = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/javascript', 'text/javascript',
        'text/x-php', 'application/x-php', 'application/x-httpd-php', 'application/x-dosexec', 'application/x-executable',
        'application/x-sharedlib', 'application/x-mach-binary', 'application/x-msdownload', 'application/x-sh', 'text/x-shellscript',
        'application/java-archive', 'application/x-elf',
    ];

    public function __construct(private AuditLogger $audit, private AlertManager $alerts, private MediaProbe $probe, private VideoProcessor $videos) {}

    /**
     * Record a file the panel has already stored on the assets disk as a
     * new asset.
     *
     * @param  array<string, mixed>  $attributes  Asset fields (workspace_id, title, tags, rights…).
     */
    public function create(array $attributes, string $path, string $originalName, User $user): Asset
    {
        $file = $this->inspect($path, $originalName);

        $asset = DB::transaction(function () use ($attributes, $file, $path, $originalName, $user): Asset {
            $asset = Asset::query()->create([
                ...Arr::only($attributes, ['workspace_id', 'brand_id', 'title', 'description', 'tags', 'rights', 'rights_holder', 'license_reference', 'rights_expire_on', 'shared_with_client']),
                'type' => AssetType::fromFile($file['mime_type'], $originalName),
                'uploaded_by_user_id' => $user->getKey(),
            ]);

            $this->recordVersion($asset, $file, $path, $originalName, $user, null);

            return $asset;
        });

        return $asset->refresh();
    }

    /**
     * Add a new file to an existing asset. It becomes current once clean.
     */
    public function addVersion(Asset $asset, string $path, string $originalName, User $user, ?string $notes = null): AssetVersion
    {
        $file = $this->inspect($path, $originalName);

        return DB::transaction(function () use ($asset, $file, $path, $originalName, $user, $notes): AssetVersion {
            $locked = Asset::query()->lockForUpdate()->findOrFail($asset->getKey());

            return $this->recordVersion($locked, $file, $path, $originalName, $user, $notes);
        });
    }

    /**
     * Store a scan result. A usable version newer than the current one
     * becomes current; an infected file is deleted and raises an alert.
     */
    public function applyScan(AssetVersion $version, ScanResult $result): void
    {
        DB::transaction(function () use ($version, $result): void {
            $locked = AssetVersion::query()->lockForUpdate()->findOrFail($version->getKey());

            $locked->forceFill([
                'scan_status' => $result->status,
                'scan_detail' => $result->detail,
                'scanned_at' => now(),
            ])->save();

            $asset = Asset::query()->lockForUpdate()->findOrFail($locked->asset_id);

            if ($result->status->isUsable()) {
                $current = $asset->current_version_id === null ? null : AssetVersion::query()->find($asset->current_version_id);

                if ($current === null || $current->number < $locked->number) {
                    $asset->forceFill(['current_version_id' => $locked->getKey()])->save();
                }
            }

            $this->audit->log('asset.scanned', "\"{$asset->title}\" version {$locked->number}: {$result->status->getLabel()}", $asset, [
                'version' => $locked->number,
                'status' => $result->status->value,
                'detail' => $result->detail,
            ]);

            $version->setRawAttributes($locked->getAttributes(), true);
        });

        if ($result->status->isUsable()) {
            $this->probe->probe($version);
            $this->videos->queue($version);
        }

        if ($result->status === AssetScanStatus::Infected) {
            $outcome = UploadScans::deleteInfected($version->disk, $version->path);

            $this->alerts->raise(
                'asset.infected.'.$version->getKey(),
                AlertSeverity::Critical,
                'Malware found in an uploaded file',
                "\"{$version->original_name}\" ({$result->detail}) {$outcome}",
                context: ['asset_id' => $version->asset_id, 'version' => $version->number],
            );
        }

        if ($result->status === AssetScanStatus::Failed) {
            $this->alerts->raise(
                'asset.scan_failed',
                AlertSeverity::Warning,
                'Uploaded files could not be scanned',
                "The malware scanner could not check \"{$version->original_name}\": {$result->detail} It stays quarantined until a scan passes (fynnhub:assets-rescan).",
                context: ['asset_id' => $version->asset_id, 'version' => $version->number],
            );
        }
    }

    /**
     * Download a usable version (the current one by default), audited.
     */
    public function download(Asset $asset, User $user, ?AssetVersion $version = null): StreamedResponse
    {
        $version ??= $asset->currentVersion;

        if ($version === null || $version->asset_id !== $asset->getKey() || ! $version->isUsable()) {
            throw ValidationException::withMessages(['file' => 'This file is not available: it has not passed the malware scan.']);
        }

        $this->audit->log('asset.downloaded', "\"{$asset->title}\" version {$version->number} downloaded", $asset, ['version' => $version->number], $user);

        return Storage::disk($version->disk)->download($version->path, $version->original_name);
    }

    /**
     * Download a ready platform version of the current video, audited.
     */
    public function downloadRendition(Asset $asset, AssetRendition $rendition, User $user): StreamedResponse
    {
        $version = $asset->currentVersion;

        if ($version === null || $rendition->asset_version_id !== $version->getKey() || ! $version->isUsable() || ! $rendition->isReady()) {
            throw ValidationException::withMessages(['file' => 'This version of the video is not ready.']);
        }

        $this->audit->log('asset.downloaded', "\"{$asset->title}\" version {$version->number}, {$rendition->kind->getLabel()}, downloaded", $asset, [
            'version' => $version->number,
            'rendition' => $rendition->kind->value,
        ], $user);

        return Storage::disk((string) $rendition->disk)->download((string) $rendition->path, $rendition->kind->fileName((string) $version->original_name));
    }

    /**
     * A short-lived link to show a clean image, or a video's thumbnail, in
     * the panel, or null when there is nothing to show or the disk cannot
     * sign links.
     */
    public function previewUrl(Asset $asset): ?string
    {
        $version = $asset->currentVersion;

        if ($version === null || ! $version->isUsable()) {
            return null;
        }

        if ($version->isVideo()) {
            $thumbnail = $version->readyRendition(RenditionKind::Thumbnail);

            return $thumbnail === null ? null : $this->temporaryUrl((string) $thumbnail->disk, (string) $thumbnail->path);
        }

        return $version->isImage() ? $this->temporaryUrl($version->disk, $version->path) : null;
    }

    /**
     * A short-lived link to play the current video's preview in the panel,
     * or null when it is not ready.
     */
    public function videoPreviewUrl(Asset $asset): ?string
    {
        $version = $asset->currentVersion;
        $preview = $version?->isUsable() ? $version->readyRendition(RenditionKind::Preview) : null;

        return $preview === null ? null : $this->temporaryUrl((string) $preview->disk, (string) $preview->path);
    }

    private function temporaryUrl(string $disk, string $path): ?string
    {
        try {
            return Storage::disk($disk)->temporaryUrl($path, now()->addMinutes((int) config('fynnhub.assets.preview_minutes')));
        } catch (RuntimeException) {
            return null;
        }
    }

    public function archive(Asset $asset, User $user): void
    {
        $asset->forceFill(['archived_at' => now()])->save();
        $this->audit->log('asset.archived', "\"{$asset->title}\" archived", $asset, user: $user);
    }

    public function restore(Asset $asset, User $user): void
    {
        $asset->forceFill(['archived_at' => null])->save();
        $this->audit->log('asset.restored', "\"{$asset->title}\" restored", $asset, user: $user);
    }

    /**
     * Another asset of the same client holding a file with this checksum.
     */
    public function findDuplicate(Asset $asset): ?Asset
    {
        $checksums = $asset->versions()->pluck('sha256');

        return Asset::query()
            ->where('workspace_id', $asset->workspace_id)
            ->whereKeyNot($asset->getKey())
            ->whereHas('versions', fn ($query) => $query->whereIn('sha256', $checksums))
            ->first();
    }

    /**
     * Check an uploaded file and read its details. A refused file is deleted.
     *
     * @return array{mime_type: ?string, size: int, sha256: string, width: ?int, height: ?int}
     */
    private function inspect(string $path, string $originalName): array
    {
        $disk = (string) config('fynnhub.assets.disk');
        $storage = Storage::disk($disk);

        if (! $storage->exists($path)) {
            throw ValidationException::withMessages(['file' => 'The uploaded file could not be found. Upload it again.']);
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $mimeType = $storage->mimeType($path) ?: null;
        $size = (int) $storage->size($path);

        $refusal = match (true) {
            ! in_array($extension, config('fynnhub.assets.allowed_extensions'), true) => 'This type of file is not accepted.',
            in_array($mimeType, self::BlockedMimeTypes, true) => 'This file could run code, so it is not accepted.',
            $size === 0 => 'The file is empty.',
            $size > (int) config('fynnhub.assets.max_asset_kilobytes') * 1024 => 'The file is larger than allowed.',
            default => null,
        };

        if ($refusal !== null) {
            $storage->delete($path);

            throw ValidationException::withMessages(['file' => $refusal]);
        }

        $stream = $storage->readStream($path);
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        $dimensions = str_starts_with((string) $mimeType, 'image/') && $size <= 50 * 1024 * 1024
            ? @getimagesizefromstring((string) $storage->get($path))
            : false;

        return [
            'mime_type' => $mimeType,
            'size' => $size,
            'sha256' => hash_final($context),
            'width' => $dimensions === false ? null : $dimensions[0],
            'height' => $dimensions === false ? null : $dimensions[1],
        ];
    }

    /**
     * @param  array{mime_type: ?string, size: int, sha256: string, width: ?int, height: ?int}  $file
     */
    private function recordVersion(Asset $asset, array $file, string $path, string $originalName, User $user, ?string $notes): AssetVersion
    {
        $version = $asset->versions()->create([
            ...$file,
            'organization_id' => $asset->organization_id,
            'number' => (int) $asset->versions()->max('number') + 1,
            'disk' => (string) config('fynnhub.assets.disk'),
            'path' => $path,
            'original_name' => mb_substr($originalName, 0, 255),
            'scan_status' => AssetScanStatus::Pending,
            'notes' => $notes === null ? null : mb_substr($notes, 0, 500),
            'uploaded_by_user_id' => $user->getKey(),
        ]);

        $this->audit->log('asset.uploaded', "\"{$asset->title}\" version {$version->number} uploaded", $asset, ['version' => $version->number, 'sha256' => $version->sha256], $user);

        ScanAssetVersion::dispatch($version->getKey())->afterCommit();

        return $version;
    }
}
