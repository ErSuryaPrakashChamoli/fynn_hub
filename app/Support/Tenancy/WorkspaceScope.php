<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limits workspace-owned models (leads) to the workspaces of a member with
 * restricted access, such as a client user of an agency.
 */
class WorkspaceScope implements Scope
{
    /**
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $workspaceIds = TenantContext::workspaceIds();

        if ($workspaceIds !== null) {
            $builder->whereIn($model->qualifyColumn('workspace_id'), $workspaceIds);
        }
    }
}
