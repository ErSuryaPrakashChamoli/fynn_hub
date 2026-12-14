<?php

namespace App\Filament\Resources\ClientRequests\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientRequestDesk;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateClientRequest extends CreateRecord
{
    protected static string $resource = ClientRequestResource::class;

    /**
     * Raise the request through the desk, for a workspace the member may
     * see (never one picked by tampering with the form).
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        if (! array_key_exists((int) $data['workspace_id'], ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your workspaces.']);
        }

        $user = Auth::user();
        assert($user instanceof User);

        return app(ClientRequestDesk::class)->raise(Workspace::query()->findOrFail($data['workspace_id']), $data, $user);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
