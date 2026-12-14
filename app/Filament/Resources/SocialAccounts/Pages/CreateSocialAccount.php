<?php

namespace App\Filament\Resources\SocialAccounts\Pages;

use App\Enums\SocialAccountStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\SocialAccounts\SocialAccountResource;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Social\SocialAccountManager;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * @property SocialAccount $record
 */
class CreateSocialAccount extends CreateRecord
{
    protected static string $resource = SocialAccountResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        $user = Auth::user();
        assert($user instanceof User);

        try {
            return app(SocialAccountManager::class)->create($data, $user);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(fn (array $messages, string $field): array => ["data.{$field}" => $messages])->all());
        }
    }

    protected function afterCreate(): void
    {
        if ($this->record->status === SocialAccountStatus::NeedsAttention) {
            Notification::make()->title('Saved, but it cannot post automatically yet')->body($this->record->last_error)->warning()->send();
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
