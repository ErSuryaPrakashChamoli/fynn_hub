<?php

use App\Enums\AlertSeverity;
use App\Enums\AssetScanStatus;
use App\Enums\CreatorBriefStatus;
use App\Enums\CreatorCampaignStatus;
use App\Enums\CreatorCollaborationStatus;
use App\Enums\CreatorDeliverableStatus;
use App\Enums\CreatorDraftReview;
use App\Enums\CreatorFileKind;
use App\Jobs\ScanUpload;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorDeliverable;
use App\Models\CreatorFile;
use App\Models\User;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Content\Scanning\UploadScans;
use App\Services\Creators\CreatorBriefs;
use App\Services\Creators\CreatorContentReviews;
use App\Services\Creators\CreatorFiles;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    Storage::fake('local');
    scansAs(ScanResult::clean());
    $this->member = User::factory()->create();
    $this->campaign = CreatorCampaign::factory()->create(['name' => 'Festive offers']);
    $this->briefs = app(CreatorBriefs::class);
    $this->reviews = app(CreatorContentReviews::class);
});

/**
 * Store a file on the creator files disk as the panel would, returning
 * its path.
 */
function creatorUpload(string $name): string
{
    $path = 'creator-files/test/'.$name;
    Storage::disk(CreatorFiles::disk())->put($path, 'content of '.$name);

    return $path;
}

/**
 * Content of a signed creator in the test campaign.
 */
function creatorContent(array $attributes = []): CreatorDeliverable
{
    $collaboration = CreatorCollaboration::factory()->contracted()->create(['creator_campaign_id' => test()->campaign->id]);

    return CreatorDeliverable::factory()->create(['creator_collaboration_id' => $collaboration->id, ...$attributes]);
}

it('raises the brief\'s version on every change and asks for approval again', function () {
    $this->briefs->save($this->campaign, "Explain gold loans in 60 seconds.\nShow the rate.", '#ad', $this->member);

    expect($this->campaign->fresh())->brief_status->toBe(CreatorBriefStatus::Draft)->brief_version->toBe(1)->brief_disclosure->toBe('#ad');

    $this->briefs->save($this->campaign, "Explain gold loans in 60 seconds.\nShow the rate.", '#ad', $this->member);
    expect($this->campaign->fresh()->brief_version)->toBe(1);

    $this->briefs->approve($this->campaign, $this->member);

    expect($this->campaign->fresh())->brief_status->toBe(CreatorBriefStatus::Approved)->brief_approved_by_user_id->toBe($this->member->id)
        ->and($this->campaign->brief_approved_at)->not->toBeNull()
        ->and(fn () => $this->briefs->approve($this->campaign, $this->member))->toThrow(ValidationException::class, 'This version of the brief is already approved.');

    $file = $this->briefs->attach($this->campaign, creatorUpload('rates.pdf'), 'rates.pdf', $this->member);

    expect($this->campaign->fresh())->brief_status->toBe(CreatorBriefStatus::Draft)->brief_version->toBe(2)->brief_approved_at->toBeNull()
        ->and($file)->kind->toBe(CreatorFileKind::Brief)->workspace_id->toBe($this->campaign->workspace_id)->file_name->toBe('rates.pdf')
        ->and($file->sha256)->toBe(hash('sha256', 'content of rates.pdf'));

    $this->briefs->save($this->campaign, 'Explain gold loans in 60 seconds.', 'Paid partnership label', $this->member);
    $this->briefs->detach($file, $this->member);

    expect($this->campaign->fresh())->brief_version->toBe(4)->brief_status->toBe(CreatorBriefStatus::Draft)
        ->and(CreatorFile::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists($file->path))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'creator_campaign.brief_saved')->pluck('description')->all())
        ->toBe(['Brief of "Festive offers" saved as version 1', 'Brief of "Festive offers" saved as version 3']);
});

it('approves a brief only once every file has passed its malware check', function (ScanResult $result, string $message) {
    Queue::fake();
    $this->briefs->save($this->campaign, 'Brief', '#ad', $this->member);
    $file = $this->briefs->attach($this->campaign, creatorUpload('guide.pdf'), 'guide.pdf', $this->member);

    if ($result->status !== AssetScanStatus::Pending) {
        app(UploadScans::class)->apply($file, $file->path, $result);
    }

    expect(fn () => $this->briefs->approve($this->campaign, $this->member))->toThrow(ValidationException::class, $message)
        ->and($this->campaign->fresh()->brief_status)->toBe(CreatorBriefStatus::Draft);

    app(UploadScans::class)->apply($file->fresh(), $file->path, ScanResult::clean());

    expect($this->briefs->approve($this->campaign, $this->member)->brief_status)->toBe(CreatorBriefStatus::Approved);
})->with([
    'still being scanned' => [new ScanResult(AssetScanStatus::Pending), '"guide.pdf" has not passed its malware check yet (Scanning).'],
    'scan failed' => [ScanResult::failed('clamd unreachable'), '"guide.pdf" has not passed its malware check yet'],
    'infected' => [ScanResult::infected('Eicar-Test-Signature'), 'Malware was found in "guide.pdf" and it was deleted. Remove it from the brief.'],
]);

it('needs the brief and its disclosure, and an open campaign', function () {
    expect(fn () => $this->briefs->save($this->campaign, '  ', '#ad', $this->member))->toThrow(ValidationException::class, 'Write the brief.')
        ->and(fn () => $this->briefs->save($this->campaign, 'Brief', ' ', $this->member))->toThrow(ValidationException::class, 'Say how creators show that the post is paid')
        ->and(fn () => $this->briefs->approve($this->campaign, $this->member))->toThrow(ValidationException::class, 'Write the brief first.');

    $this->campaign->update(['status' => CreatorCampaignStatus::Completed]);
    $path = creatorUpload('late.pdf');

    expect(fn () => $this->briefs->attach($this->campaign, $path, 'late.pdf', $this->member))->toThrow(ValidationException::class, 'This campaign is Completed.')
        ->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(CreatorFile::query()->count())->toBe(0);
});

it('sends creators only an approved brief, once per version', function () {
    $priya = CreatorCollaboration::factory()->contracted()->create(['creator_campaign_id' => $this->campaign->id]);
    $declined = CreatorCollaboration::factory()->create(['creator_campaign_id' => $this->campaign->id, 'status' => CreatorCollaborationStatus::Declined]);
    $this->briefs->save($this->campaign, 'Brief', '#ad', $this->member);

    expect(fn () => $this->briefs->markSent($priya, $this->member))->toThrow(ValidationException::class, 'Approve the brief before sending it.');

    $this->briefs->approve($this->campaign, $this->member);
    $this->briefs->markSent($priya->fresh(), $this->member);

    expect($priya->fresh())->brief_sent_version->toBe(1)->brief_sent_at->not->toBeNull()
        ->and(fn () => $this->briefs->markSent($priya->fresh(), $this->member))->toThrow(ValidationException::class, 'already has version 1 of the brief')
        ->and(fn () => $this->briefs->markSent($declined, $this->member))->toThrow(ValidationException::class, 'no longer in the campaign');

    $this->briefs->save($this->campaign, 'Brief, with the new rate', '#ad', $this->member);

    expect(fn () => $this->briefs->markSent($priya->fresh(), $this->member))->toThrow(ValidationException::class, 'Approve the brief before sending it.');

    $this->briefs->approve($this->campaign, $this->member);

    expect($this->briefs->markSent($priya->fresh(), $this->member)->brief_sent_version)->toBe(2);
});

it('numbers drafts and approves only the latest one, sending content back when changes are asked', function () {
    $content = creatorContent();
    $first = $this->reviews->submit($content, creatorUpload('cut-1.mp4'), 'cut-1.mp4', 'First cut', $this->member);

    expect($first)->version->toBe(1)->review_status->toBe(CreatorDraftReview::Pending)->note->toBe('First cut')->workspace_id->toBe($content->workspace_id)
        ->and($content->fresh()->status)->toBe(CreatorDeliverableStatus::Submitted)
        ->and(fn () => $this->reviews->review($first, false, ' ', $this->member))->toThrow(ValidationException::class, 'Say what the creator should change.');

    $this->reviews->review($first, false, 'Show the rate on screen', $this->member);

    expect($first->fresh())->review_status->toBe(CreatorDraftReview::ChangesRequested)->review_note->toBe('Show the rate on screen')->reviewed_by_user_id->toBe($this->member->id)
        ->and($content->fresh()->status)->toBe(CreatorDeliverableStatus::Planned);

    $second = $this->reviews->submit($content->fresh(), creatorUpload('cut-2.mp4'), 'cut-2.mp4', null, $this->member);

    expect($second->version)->toBe(2)
        ->and(fn () => $this->reviews->review($first->fresh(), true, null, $this->member))->toThrow(ValidationException::class, 'A newer draft was sent. Review that one.');

    $this->reviews->review($second, true, 'Looks good', $this->member);

    expect($content->fresh()->status)->toBe(CreatorDeliverableStatus::Approved)
        ->and($second->fresh()->review_status)->toBe(CreatorDraftReview::Approved)
        ->and(fn () => $this->reviews->review($second->fresh(), true, null, $this->member))->toThrow(ValidationException::class, 'This draft has already been reviewed.');

    $third = $this->reviews->submit($content->fresh(), creatorUpload('cut-3.mp4'), 'cut-3.mp4', 'Changed the music', $this->member);

    $this->campaign->update(['status' => CreatorCampaignStatus::Cancelled]);

    expect($third->version)->toBe(3)
        ->and($content->fresh()->status)->toBe(CreatorDeliverableStatus::Submitted)
        ->and(fn () => $this->reviews->review($third->fresh(), true, null, $this->member))->toThrow(ValidationException::class, 'This campaign is Cancelled.')
        ->and(AuditLog::query()->where('action', 'like', 'creator_campaign.draft_%')->pluck('description')->all())->toBe([
            'Draft 1 of "'.$content->title.'" sent for review',
            'Draft 1 of "'.$content->title.'" sent back for changes',
            'Draft 2 of "'.$content->title.'" sent for review',
            'Draft 2 of "'.$content->title.'" approved',
            'Draft 3 of "'.$content->title.'" sent for review',
        ]);
});

it('holds a draft back until its malware scan passes, and deletes an infected one', function () {
    scansAs(ScanResult::infected('Eicar-Test-Signature'));
    $content = creatorContent();
    $draft = $this->reviews->submit($content, creatorUpload('cut.mp4'), 'cut.mp4', null, $this->member);

    expect($draft->fresh()->scanStatus())->toBe(AssetScanStatus::Infected)
        ->and(Storage::disk('local')->exists($draft->path))->toBeFalse()
        ->and(Alert::query()->where('severity', AlertSeverity::Critical)->sole()->message)->toContain('Draft 1 of "'.$content->title.'"')
        ->and(fn () => $this->reviews->review($draft, true, null, $this->member))->toThrow(ValidationException::class, 'Malware was found in the file')
        ->and(fn () => app(CreatorFiles::class)->download($draft->fresh(), $this->member))->toThrow(ValidationException::class, 'Malware was found in the file')
        ->and($content->fresh()->status)->toBe(CreatorDeliverableStatus::Submitted);

    Queue::fake();
    $waiting = $this->reviews->submit($content->fresh(), creatorUpload('cut-again.mp4'), 'cut-again.mp4', null, $this->member);

    expect(fn () => $this->reviews->review($waiting, true, null, $this->member))->toThrow(ValidationException::class, 'still being checked for malware');

    app(UploadScans::class)->apply($waiting->fresh(), $waiting->path, ScanResult::clean());
    $this->reviews->review($waiting, true, null, $this->member);

    expect($content->fresh()->status)->toBe(CreatorDeliverableStatus::Approved);

    app(CreatorFiles::class)->download($waiting->fresh(), $this->member);

    expect(AuditLog::query()->where('action', 'creator_file.downloaded')->sole()->description)->toBe('Draft 2 of "'.$content->title.'" downloaded');
});

it('takes drafts only for content still in the works, from creators still in the campaign', function (Closure $content, string $message) {
    $path = creatorUpload('cut.mp4');

    expect(fn () => $this->reviews->submit($content(), $path, 'cut.mp4', null, $this->member))->toThrow(ValidationException::class, $message)
        ->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(CreatorFile::query()->count())->toBe(0);
})->with([
    'published' => [fn () => creatorContent(['status' => CreatorDeliverableStatus::Published, 'published_url' => 'https://x.test/p', 'published_on' => '2026-12-14']), 'not Published content'],
    'missed' => [fn () => creatorContent(['status' => CreatorDeliverableStatus::Missed]), 'not Missed content'],
    'creator cancelled' => [fn () => CreatorDeliverable::factory()->create(['creator_collaboration_id' => CreatorCollaboration::factory()->create(['creator_campaign_id' => test()->campaign->id, 'status' => CreatorCollaborationStatus::Cancelled])]), 'no longer in the campaign'],
    'campaign closed' => [function () {
        $content = creatorContent();
        test()->campaign->update(['status' => CreatorCampaignStatus::Cancelled]);

        return $content;
    }, 'This campaign is Cancelled.'],
]);

it('scans creator files again once a scanner is configured', function () {
    $failed = CreatorFile::factory()->create(['scan_status' => AssetScanStatus::Failed]);
    $clean = CreatorFile::factory()->create();
    Queue::fake();

    $this->artisan('fynnhub:assets-rescan')->expectsOutputToContain('1 files queued for scanning.')->assertSuccessful();

    expect($failed->fresh()->scanStatus())->toBe(AssetScanStatus::Pending)
        ->and($clean->fresh()->scanStatus())->toBe(AssetScanStatus::Clean);
    Queue::assertPushed(ScanUpload::class, fn (ScanUpload $job): bool => $job->model === CreatorFile::class && $job->id === $failed->id);
});
