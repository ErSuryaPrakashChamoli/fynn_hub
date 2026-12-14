<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\Resources\Assets\AssetResource;
use App\Models\Asset;
use App\Models\AssetCollection;
use App\Models\Brand;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Edits an asset's details and rights. Files change only by uploading a
 * new version.
 *
 * @property Asset $record
 */
class EditAsset extends EditRecord
{
    protected static string $resource = AssetResource::class;

    /**
     * @var list<int>
     */
    private array $collectionIds = [];

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'collection_ids' => $this->record->collections()->pluck('asset_collections.id')->all()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (filled($data['brand_id'] ?? null) && ! Brand::query()->whereKey($data['brand_id'])->where('workspace_id', $this->record->workspace_id)->exists()) {
            throw ValidationException::withMessages(['data.brand_id' => 'Choose a brand of this client.']);
        }

        $this->collectionIds = AssetCollection::query()->where('workspace_id', $this->record->workspace_id)->whereKey($data['collection_ids'] ?? [])->pluck('id')->all();

        return Arr::only($data, ['title', 'brand_id', 'tags', 'description', 'rights', 'rights_holder', 'license_reference', 'rights_expire_on', 'shared_with_client']);
    }

    protected function afterSave(): void
    {
        $this->record->collections()->sync($this->collectionIds);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
