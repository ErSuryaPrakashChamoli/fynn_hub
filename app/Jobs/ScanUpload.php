<?php

namespace App\Jobs;

use App\Enums\AssetScanStatus;
use App\Services\Content\Scanning\MalwareScanner;
use App\Services\Content\Scanning\ScannedUpload;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Content\Scanning\UploadScans;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Scans the file of a client document or an expense receipt. An
 * unreachable scanner is retried; after the last attempt the file stays
 * held back as "scan failed".
 */
class ScanUpload implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public int $uniqueFor = 900;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300];

    /**
     * @param  class-string<Model&ScannedUpload>  $model
     */
    public function __construct(public string $model, public int $id, public string $path)
    {
        $this->onQueue('assets');
    }

    public function uniqueId(): string
    {
        return 'upload-scan:'.$this->model.':'.$this->id.':'.sha1($this->path);
    }

    public function handle(MalwareScanner $scanner, UploadScans $scans): void
    {
        $upload = $this->upload();

        if ($upload === null || ! in_array($upload->scanStatus(), [AssetScanStatus::Pending, AssetScanStatus::Failed, AssetScanStatus::NotScanned], true)) {
            return;
        }

        $file = $upload->scannedFile();

        if ($file === null || $file['path'] !== $this->path) {
            return;
        }

        TenantContext::run((int) $upload->getAttribute('organization_id'), function () use ($scanner, $scans, $upload, $file): void {
            $result = $scanner->scan($file['disk'], $file['path']);

            if ($result->status === AssetScanStatus::Failed && $this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 300);

                return;
            }

            $scans->apply($upload, $file['path'], $result);
        });
    }

    public function failed(?Throwable $exception): void
    {
        $upload = $this->upload();

        if ($upload === null || $upload->scanStatus() !== AssetScanStatus::Pending) {
            return;
        }

        TenantContext::run((int) $upload->getAttribute('organization_id'), fn () => app(UploadScans::class)->apply(
            $upload,
            $this->path,
            ScanResult::failed('The scan stopped: '.($exception?->getMessage() ?? 'unknown error')),
        ));
    }

    /**
     * @return (Model&ScannedUpload)|null
     */
    private function upload(): ?Model
    {
        if (! is_a($this->model, ScannedUpload::class, true) || ! is_a($this->model, Model::class, true)) {
            return null;
        }

        /** @var (Model&ScannedUpload)|null */
        return $this->model::query()->withoutGlobalScopes()->find($this->id);
    }
}
