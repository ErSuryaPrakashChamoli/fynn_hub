<?php

use App\Enums\AlertStatus;
use App\Enums\AssetScanStatus;
use App\Enums\AssetType;
use App\Jobs\ScanAssetVersion;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\AssetVersion;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Platform\WorkspaceManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->admin()->create();
    $this->library = app(AssetLibrary::class);
    $this->workspaceId = app(WorkspaceManager::class)->defaultFor($this->organization->id)->id;
});

/**
 * Store a file where the panel's upload field would put it.
 */
function storedUpload(UploadedFile $file): string
{
    return Storage::disk('local')->putFile('assets/'.test()->organization->id, $file);
}

/**
 * Upload a new asset as the test user.
 */
function uploadAsset(?UploadedFile $file = null, array $attributes = []): Asset
{
    $file ??= UploadedFile::fake()->image('diwali.png', 1080, 1350);

    return test()->library->create(
        ['workspace_id' => test()->workspaceId, 'title' => 'Diwali offer', 'rights' => 'owned', ...$attributes],
        storedUpload($file),
        $file->getClientOriginalName(),
        test()->user,
    );
}

it('records an upload with its checksum and size and makes it current once scanned clean', function () {
    scansAs(ScanResult::clean());

    $asset = uploadAsset();
    $version = $asset->versions()->sole();

    expect($asset)
        ->type->toBe(AssetType::Image)
        ->current_version_id->toBe($version->id)
        ->and($version)
        ->number->toBe(1)
        ->original_name->toBe('diwali.png')
        ->scan_status->toBe(AssetScanStatus::Clean)
        ->width->toBe(1080)
        ->height->toBe(1350)
        ->sha256->toBe(hash('sha256', Storage::disk('local')->get($version->path)));

    $this->library->download($asset, $this->user);
    expect(AuditLog::query()->where('action', 'asset.downloaded')->count())->toBe(1);
});

it('keeps files quarantined while no scanner is configured, unless unscanned files are allowed', function () {
    $quarantined = uploadAsset();

    expect($quarantined->current_version_id)->toBeNull()
        ->and($quarantined->versions()->sole()->scan_status)->toBe(AssetScanStatus::NotScanned)
        ->and(fn () => $this->library->download($quarantined, $this->user))->toThrow(ValidationException::class);

    config(['fynnhub.assets.allow_unscanned' => true]);

    expect(uploadAsset()->current_version_id)->not->toBeNull();
});

it('deletes an infected file, raises an alert and keeps the previous version current', function () {
    scansAs(ScanResult::clean());
    $asset = uploadAsset();
    $clean = $asset->current_version_id;

    scansAs(ScanResult::infected('Eicar-Test-Signature'));
    $infected = $this->library->addVersion($asset, storedUpload(UploadedFile::fake()->image('v2.png')), 'v2.png', $this->user);

    expect($asset->fresh()->current_version_id)->toBe($clean)
        ->and($infected->fresh())->scan_status->toBe(AssetScanStatus::Infected)->scan_detail->toBe('Eicar-Test-Signature')
        ->and(Storage::disk('local')->exists($infected->path))->toBeFalse()
        ->and(Alert::query()->where('key', 'asset.infected.'.$infected->id)->sole()->status)->toBe(AlertStatus::Open)
        ->and(fn () => $this->library->download($asset, $this->user, $infected->fresh()))->toThrow(ValidationException::class);
});

it('makes a newer clean version current', function () {
    scansAs(ScanResult::clean());
    $asset = uploadAsset();

    $second = $this->library->addVersion($asset, storedUpload(UploadedFile::fake()->image('v2.png')), 'v2.png', $this->user, 'Brighter colours');

    expect($asset->fresh()->current_version_id)->toBe($second->id)
        ->and($second)->number->toBe(2)->notes->toBe('Brighter colours');
});

it('never lets an older version that finishes scanning later replace a newer current one', function () {
    $asset = uploadAsset();
    $first = $asset->versions()->sole();
    $second = $this->library->addVersion($asset, storedUpload(UploadedFile::fake()->image('v2.png')), 'v2.png', $this->user);

    $this->library->applyScan($second, ScanResult::clean());
    $this->library->applyScan($first, ScanResult::clean());

    expect($asset->fresh()->current_version_id)->toBe($second->id);
});

it('refuses files that are not accepted and deletes them', function (Closure $file, string $name) {
    $path = 'assets/'.$this->organization->id.'/upload';
    Storage::disk('local')->put($path, $file());

    expect(fn () => $this->library->create(['workspace_id' => $this->workspaceId, 'title' => 'x', 'rights' => 'owned'], $path, $name, $this->user))
        ->toThrow(ValidationException::class);

    expect(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(Asset::query()->count())->toBe(0);
})->with([
    'executable extension' => [fn () => 'MZ binary', 'setup.exe'],
    'web page disguised as an image' => [fn () => '<html><script>alert(1)</script></html>', 'banner.png'],
    'empty file' => [fn () => '', 'empty.pdf'],
]);

it('retries an unreachable scanner and leaves the file quarantined as failed after the last attempt', function () {
    scansAs(ScanResult::failed('The scanner could not be reached.'));
    $asset = uploadAsset();
    $version = $asset->versions()->sole();

    expect($version->scan_status)->toBe(AssetScanStatus::Pending);

    (new ScanAssetVersion($version->id))->failed(new RuntimeException('timed out'));

    expect($version->fresh()->scan_status)->toBe(AssetScanStatus::Failed)
        ->and($asset->fresh()->current_version_id)->toBeNull()
        ->and(Alert::query()->where('key', 'asset.scan_failed')->exists())->toBeTrue();
});

it('rescans files once a scanner is configured', function () {
    $asset = uploadAsset();
    scansAs(ScanResult::clean());

    $this->artisan('fynnhub:assets-rescan')->assertSuccessful();

    expect($asset->fresh()->current_version_id)->toBe(AssetVersion::query()->sole()->id);
});
