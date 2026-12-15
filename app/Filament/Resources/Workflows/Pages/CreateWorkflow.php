<?php

namespace App\Filament\Resources\Workflows\Pages;

use App\Enums\WorkflowStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Workflows\WorkflowResource;
use App\Filament\Support\DomainRules;
use App\Models\Workflow;
use App\Services\Marketing\Workflows\WorkflowDefinition;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/**
 * Workflows start as drafts; they are switched on from their page.
 *
 * @property Workflow $record
 */
class CreateWorkflow extends CreateRecord
{
    protected static string $resource = WorkflowResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $workspaceId = (int) ($data['workspace_id'] ?? 0);

        if (! array_key_exists($workspaceId, ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        if (Workflow::query()->where('workspace_id', $workspaceId)->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another workflow for this client has this name.']);
        }

        $definition = DomainRules::attempt(fn (): array => WorkflowDefinition::check([
            ...$data,
            'steps' => WorkflowResource::stepsFromBuilder((array) ($data['steps'] ?? [])),
        ], $workspaceId));

        return [
            'workspace_id' => $workspaceId,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            ...$definition,
            'status' => WorkflowStatus::Draft,
            'created_by_user_id' => Filament::auth()->id(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
