<?php

namespace App\Filament\Resources\Deliverables\Pages;

use App\Enums\DeliverableStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Deliverables\DeliverableResource;
use App\Filament\Support\Months;
use App\Models\Deliverable;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Services\Delivery\DeliveryTracker;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateDeliverable extends CreateRecord
{
    protected static string $resource = DeliverableResource::class;

    /**
     * Add a deliverable by hand, for a visible workspace and one of its
     * agreements, then assign it through the tracker.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        if (! array_key_exists((int) $data['workspace_id'], ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your workspaces.']);
        }

        if (filled($data['service_agreement_id'] ?? null)
            && ! ServiceAgreement::query()->whereKey($data['service_agreement_id'])->where('workspace_id', $data['workspace_id'])->exists()) {
            throw ValidationException::withMessages(['data.service_agreement_id' => 'Choose an agreement of this client.']);
        }

        return DB::transaction(function () use ($data): Deliverable {
            $deliverable = Deliverable::query()->create([
                ...Arr::only($data, ['workspace_id', 'service_agreement_id', 'kind', 'title', 'due_on', 'estimated_hours', 'description']),
                'period_start' => Months::parse($data['period'] ?? null)->toDateString(),
                'status' => DeliverableStatus::Planned,
            ]);

            if (filled($data['assigned_to_user_id'] ?? null)) {
                $user = Auth::user();
                assert($user instanceof User);

                try {
                    app(DeliveryTracker::class)->assign($deliverable, User::query()->findOrFail($data['assigned_to_user_id']), $user);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['data.assigned_to_user_id' => $exception->errors()['assigned_to_user_id'] ?? 'Choose a member of the delivery team.']);
                }
            }

            return $deliverable;
        });
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
