<?php

namespace App\Services\Seo;

use App\Enums\SeoAuditStatus;
use App\Jobs\RunSeoAudit;
use App\Models\SeoAudit;
use App\Models\SeoCompetitor;
use App\Models\SeoProject;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Security\OutboundUrlGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Starts site audits (one at a time per project, only for sites FynnHub may
 * call), runs the ones a project's schedule makes due, and keeps the list
 * of competitors.
 */
class SeoProjects
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  User|null  $actor  null for an audit the schedule started
     *
     * @throws ValidationException
     */
    public function requestAudit(SeoProject $project, ?User $actor, ?int $maxPages = null): SeoAudit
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
                'requested_by_user_id' => $actor?->getKey(),
            ]);
        });

        $this->audit->log('seo_audit.requested', "Site audit of {$project->domain} ".($actor === null ? 'started on schedule' : 'requested'), $audit, user: $actor);

        RunSeoAudit::dispatch($audit->getKey());

        return $audit;
    }

    /**
     * Whether the project's schedule calls for an audit now: none ran or
     * was asked for within its interval, and none is waiting or running.
     */
    public function auditIsDue(SeoProject $project): bool
    {
        $days = $project->audit_frequency->days();
        $last = $project->audits()->latest('id')->first();

        return $days !== null
            && $project->is_active
            && ! in_array($last?->status, [SeoAuditStatus::Queued, SeoAuditStatus::Running], true)
            && ($last === null || $last->created_at->lte(now()->subDays($days)));
    }

    /**
     * @throws ValidationException
     */
    public function addCompetitor(SeoProject $project, string $domain, ?string $name, User $actor): SeoCompetitor
    {
        $domain = SeoProject::normaliseDomain($domain);

        if (preg_match('/^(?=.{4,190}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
            throw ValidationException::withMessages(['domain' => 'Enter the competitor\'s domain, such as rival.com.']);
        }

        if ($domain === $project->domain) {
            throw ValidationException::withMessages(['domain' => 'This is the site itself.']);
        }

        return DB::transaction(function () use ($project, $domain, $name, $actor): SeoCompetitor {
            SeoProject::query()->lockForUpdate()->findOrFail($project->getKey());

            if ($project->competitors()->where('domain', $domain)->exists()) {
                throw ValidationException::withMessages(['domain' => "{$domain} is already a competitor of this site."]);
            }

            if ($project->competitors()->count() >= (int) config('fynnhub.seo.max_competitors')) {
                throw ValidationException::withMessages(['domain' => 'A site can be compared with '.config('fynnhub.seo.max_competitors').' competitors at most.']);
            }

            $competitor = $project->competitors()->create([
                'workspace_id' => $project->workspace_id,
                'domain' => $domain,
                'name' => filled($name) ? mb_substr(trim($name), 0, 150) : null,
            ]);

            $this->audit->log('seo_competitor.added', "{$domain} added as a competitor of {$project->domain}", $project, ['competitor_id' => $competitor->getKey()], $actor);

            return $competitor;
        });
    }
}
