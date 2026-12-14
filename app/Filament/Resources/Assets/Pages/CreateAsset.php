<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\Asset;
use App\Models\AssetCollection;
use App\Models\User;
use App\Services\Content\AssetLibrary;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * @property Asset $record
 */
class CreateAsset extends CreateRecord
{
    protected static string $resource = AssetResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            Storage::disk((string) config('fynnhub.assets.disk'))->delete((string) $data['file']);

            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        $user = Auth::user();
        assert($user instanceof User);

        try {
            $asset = app(AssetLibrary::class)->create($data, (string) $data['file'], (string) ($data['original_name'] ?? basename((string) $data['file'])), $user);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['data.file' => collect($exception->errors())->flatten()->all()]);
        }

        $collectionIds = AssetCollection::query()->where('workspace_id', $asset->workspace_id)->whereKey($data['collection_ids'] ?? [])->pluck('id');
        $asset->collections()->sync($collectionIds);

        return $asset;
    }

    protected function afterCreate(): void
    {
        $duplicate = app(AssetLibrary::class)->findDuplicate($this->record);

        if ($duplicate !== null) {
            Notification::make()->title('The same file is already in the library')->body("\"{$duplicate->title}\" holds an identical file.")->warning()->send();
        }

        if ($this->record->versions()->first()?->isUsable() !== true) {
            Notification::make()->title('Uploaded, quarantined until the malware scan passes')->info()->send();
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
