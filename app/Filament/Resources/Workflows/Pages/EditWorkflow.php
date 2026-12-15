<?php

namespace App\Filament\Resources\Workflows\Pages;

use App\Filament\Resources\Workflows\WorkflowResource;
use App\Filament\Support\DomainRules;
use App\Models\Workflow;
use App\Services\Marketing\Workflows\WorkflowDefinition;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

/**
 * Drafts only (the policy refuses the rest).
 *
 * @property Workflow $record
 */
class EditWorkflow extends EditRecord
{
    protected static string $resource = WorkflowResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'steps' => WorkflowResource::stepsToBuilder((array) ($data['steps'] ?? []))];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (Workflow::query()->where('workspace_id', $this->record->workspace_id)->where('name', $data['name'])->whereKeyNot($this->record->getKey())->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another workflow for this client has this name.']);
        }

        $definition = DomainRules::attempt(fn (): array => WorkflowDefinition::check([
            ...$data,
            'steps' => WorkflowResource::stepsFromBuilder((array) ($data['steps'] ?? [])),
        ], $this->record->workspace_id));

        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            ...$definition,
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
