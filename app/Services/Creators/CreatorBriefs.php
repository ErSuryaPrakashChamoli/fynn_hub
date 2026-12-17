<?php

namespace App\Services\Creators;

use App\Enums\AssetScanStatus;
use App\Enums\CreatorBriefStatus;
use App\Enums\CreatorCollaborationStatus;
use App\Enums\CreatorFileKind;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorFile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The brief a campaign's creators work from: its text, the disclosure each
 * post must carry and its attachments. Every change raises its version and
 * makes it wait for approval; it is approved only once every attachment
 * has passed its malware scan, and only an approved version is sent.
 */
class CreatorBriefs
{
    public function __construct(private AuditLogger $audit, private CreatorFiles $files) {}

    /**
     * Write or change the brief. Saving the same text again changes
     * nothing.
     */
    public function save(CreatorCampaign $campaign, ?string $brief, ?string $disclosure, User $actor): CreatorCampaign
    {
        $this->assertOpen($campaign);
        $brief = trim((string) $brief);
        $disclosure = trim((string) $disclosure);

        if ($brief === '') {
            throw ValidationException::withMessages(['brief' => 'Write the brief.']);
        }

        if ($disclosure === '') {
            throw ValidationException::withMessages(['brief_disclosure' => 'Say how creators show that the post is paid, for example "#ad" or the platform\'s paid partnership label.']);
        }

        if ($campaign->brief_status !== null && $campaign->brief === $brief && $campaign->brief_disclosure === $disclosure) {
            return $campaign;
        }

        return DB::transaction(function () use ($campaign, $brief, $disclosure, $actor): CreatorCampaign {
            $locked = $this->lock($campaign);
            $locked->forceFill(['brief' => $brief, 'brief_disclosure' => mb_substr($disclosure, 0, 200)]);
            $this->changed($locked);
            $locked->save();
            $this->audit->log('creator_campaign.brief_saved', "Brief of \"{$locked->name}\" saved as version {$locked->brief_version}", $locked, ['version' => $locked->brief_version], $actor);

            return $campaign->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Attach a file the panel stored to the brief. A written brief becomes
     * a new version waiting for approval.
     */
    public function attach(CreatorCampaign $campaign, string $path, string $fileName, User $actor): CreatorFile
    {
        return $this->files->withUpload($path, function () use ($campaign, $path, $fileName, $actor): CreatorFile {
            $this->assertOpen($campaign);

            return DB::transaction(function () use ($campaign, $path, $fileName, $actor): CreatorFile {
                $locked = $this->lock($campaign);
                $file = $this->files->record(CreatorFileKind::Brief, ['workspace_id' => $locked->workspace_id, 'creator_campaign_id' => $locked->getKey()], $path, $fileName, null, $actor);
                $this->changed($locked);
                $locked->save();
                $this->audit->log('creator_campaign.brief_file_added', "\"{$file->file_name}\" attached to the brief of \"{$locked->name}\"", $locked, ['file' => $file->getKey(), 'version' => $locked->brief_version], $actor);
                $campaign->setRawAttributes($locked->getAttributes(), true);

                return $file;
            });
        });
    }

    public function detach(CreatorFile $file, User $actor): void
    {
        $campaign = $file->campaign;

        if ($file->kind !== CreatorFileKind::Brief || $campaign === null) {
            throw ValidationException::withMessages(['file' => 'This file is not attached to a brief.']);
        }

        $this->assertOpen($campaign);

        DB::transaction(function () use ($file, $campaign, $actor): void {
            $locked = $this->lock($campaign);
            $this->files->delete($file, $actor);
            $this->changed($locked);
            $locked->save();
            $this->audit->log('creator_campaign.brief_file_removed', "\"{$file->file_name}\" removed from the brief of \"{$locked->name}\"", $locked, ['version' => $locked->brief_version], $actor);
        });
    }

    /**
     * Approve the brief as it stands, once every attachment has passed its
     * malware scan.
     */
    public function approve(CreatorCampaign $campaign, User $actor): CreatorCampaign
    {
        $this->assertOpen($campaign);

        return DB::transaction(function () use ($campaign, $actor): CreatorCampaign {
            $locked = $this->lock($campaign);

            if ($locked->brief_status !== CreatorBriefStatus::Draft) {
                throw ValidationException::withMessages(['brief' => $locked->brief_status === CreatorBriefStatus::Approved ? 'This version of the brief is already approved.' : 'Write the brief first.']);
            }

            foreach ($locked->briefFiles()->orderBy('id')->get() as $file) {
                if (! $this->files->isUsable($file)) {
                    throw ValidationException::withMessages(['brief' => $file->scanStatus() === AssetScanStatus::Infected
                        ? "Malware was found in \"{$file->file_name}\" and it was deleted. Remove it from the brief."
                        : "\"{$file->file_name}\" has not passed its malware check yet ({$file->scanStatus()->getLabel()})."]);
                }
            }

            $locked->forceFill(['brief_status' => CreatorBriefStatus::Approved, 'brief_approved_by_user_id' => $actor->getKey(), 'brief_approved_at' => now()])->save();
            $this->audit->log('creator_campaign.brief_approved', "Version {$locked->brief_version} of the brief of \"{$locked->name}\" approved", $locked, ['version' => $locked->brief_version], $actor);

            return $campaign->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Record that the creator was sent the approved brief.
     */
    public function markSent(CreatorCollaboration $collaboration, User $actor): CreatorCollaboration
    {
        $campaign = $collaboration->campaign;
        $this->assertOpen($campaign);

        if (in_array($collaboration->status, [CreatorCollaborationStatus::Declined, CreatorCollaborationStatus::Cancelled], true)) {
            throw ValidationException::withMessages(['brief' => 'This creator is no longer in the campaign.']);
        }

        if ($campaign->brief_status !== CreatorBriefStatus::Approved) {
            throw ValidationException::withMessages(['brief' => 'Approve the brief before sending it.']);
        }

        if ($collaboration->brief_sent_version === $campaign->brief_version) {
            throw ValidationException::withMessages(['brief' => "{$collaboration->creator->name} already has version {$campaign->brief_version} of the brief."]);
        }

        $collaboration->forceFill(['brief_sent_version' => $campaign->brief_version, 'brief_sent_at' => now()])->save();
        $this->audit->log('creator_campaign.brief_sent', "Version {$campaign->brief_version} of the brief sent to {$collaboration->creator->name}", $collaboration, ['version' => $campaign->brief_version], $actor);

        return $collaboration;
    }

    /**
     * A written brief that changes becomes a new version waiting for
     * approval.
     */
    private function changed(CreatorCampaign $campaign): void
    {
        if (blank($campaign->brief)) {
            return;
        }

        $campaign->forceFill([
            'brief_status' => CreatorBriefStatus::Draft,
            'brief_version' => $campaign->brief_version + 1,
            'brief_approved_by_user_id' => null,
            'brief_approved_at' => null,
        ]);
    }

    private function lock(CreatorCampaign $campaign): CreatorCampaign
    {
        return CreatorCampaign::query()->whereKey($campaign->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assertOpen(CreatorCampaign $campaign): void
    {
        if (! $campaign->status->isOpen()) {
            throw ValidationException::withMessages(['campaign' => "This campaign is {$campaign->status->getLabel()}. Reopen it to make changes."]);
        }
    }
}
