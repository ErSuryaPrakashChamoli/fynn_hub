<?php

namespace App\Services\Seo;

use App\Enums\SeoAuditStatus;
use App\Jobs\RunSeoAudit;
use App\Models\SeoAudit;
use App\Models\SeoProject;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Security\OutboundUrlGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Starts site audits: one at a time per project, only for sites FynnHub
 * may call.
 */
class SeoProjects
{
    public function __construct(private AuditLogger $audit) {}

    public function requestAudit(SeoProject $project, User $actor, ?int $maxPages = null): SeoAudit
    {
        if (($problem = OutboundUrlGuard::problem($project->start_url)) !== null) {
            throw ValidationException::withMessages(['start_url' => $problem]);
        }

        $audit = DB::transaction(function () use ($project, $actor, $maxPages): SeoAudit {
            SeoProject::query()->lockForUpdate()->findOrFail($project->getKey());

            if ($project->audits()->whereIn('status', [SeoAuditStatus::Queued, SeoAuditStatus::Running])->exists()) {
                throw ValidationException::withMessages(['audit' => 'An audit of this site is already running.']);
            }

            return $project->audits()->create([
                'status' => SeoAuditStatus::Queued,
                'max_pages' => max(1, min((int) config('fynnhub.seo.audit_max_pages'), $maxPages ?? (int) config('fynnhub.seo.audit_max_pages'))),
                'requested_by_user_id' => $actor->getKey(),
            ]);
        });

        $this->audit->log('seo_audit.requested', "Site audit of {$project->domain} requested", $audit, user: $actor);

        RunSeoAudit::dispatch($audit->getKey());

        return $audit;
    }
}
