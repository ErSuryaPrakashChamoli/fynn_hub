<?php

namespace Database\Factories;

use App\Enums\AssetScanStatus;
use App\Enums\ClientDocumentStatus;
use App\Enums\ClientDocumentType;
use App\Models\ClientDocument;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientDocument>
 */
class ClientDocumentFactory extends Factory
{
    /**
     * A document record of the default workspace. The file itself is not
     * created: tests that download it put one on a fake disk.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'type' => ClientDocumentType::Contract,
            'title' => 'Retainer agreement',
            'status' => ClientDocumentStatus::Signed,
            'disk' => 'local',
            'path' => 'client-documents/'.fake()->uuid().'.pdf',
            'file_name' => 'retainer.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'sha256' => hash('sha256', fake()->uuid()),
            'scan_status' => AssetScanStatus::Clean,
        ];
    }

    public function sharedWithClient(): static
    {
        return $this->state(fn (array $attributes) => ['shared_with_client' => true]);
    }
}
