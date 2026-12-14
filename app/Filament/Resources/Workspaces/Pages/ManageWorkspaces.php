<?php

namespace App\Filament\Resources\Workspaces\Pages;

use App\Filament\Resources\Workspaces\WorkspaceResource;
use App\Filament\Support\DomainRules;
use App\Models\Workspace;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Arr;

class ManageWorkspaces extends ManageRecords
{
    protected static string $resource = WorkspaceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->using(fn (array $data): Workspace => DomainRules::attempt(fn (): Workspace => app(WorkspaceManager::class)->create(
                    TenantContext::organization(),
                    Arr::only($data, ['name', 'legal_name', 'tax_id', 'billing_address', 'industry', 'website_url', 'account_manager_user_id', 'client_since', 'notes']),
                ))),
        ];
    }
}
