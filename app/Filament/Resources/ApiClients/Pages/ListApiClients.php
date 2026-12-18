<?php

namespace App\Filament\Resources\ApiClients\Pages;

use App\Enums\ApiClientKind;
use App\Filament\Resources\ApiClients\ApiClientResource;
use App\Filament\Resources\ApiClients\Concerns\ShowsIssuedCredentials;
use App\Filament\Resources\ApiClients\Schemas\ApiClientForm;
use App\Models\ApiClient;
use App\Models\LeadSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Security\ApiClientIssuer;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ListApiClients extends ListRecords
{
    use ShowsIssuedCredentials;

    protected static string $resource = ApiClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('issue')
                ->label('Issue API client')
                ->icon(Heroicon::OutlinedPlus)
                ->visible(fn (): bool => Gate::allows('create', ApiClient::class))
                ->schema(ApiClientForm::fields(includeKind: true))
                ->modalWidth('2xl')
                ->action(function (array $data, ApiClientIssuer $issuer): void {
                    abort_unless(Gate::allows('create', ApiClient::class), 403);

                    /** @var User $user */
                    $user = Auth::user();

                    $credentials = $issuer->issue(
                        $data['name'],
                        $data['kind'] instanceof ApiClientKind ? $data['kind'] : ApiClientKind::from($data['kind']),
                        filled($data['lead_source_id'] ?? null) ? LeadSource::query()->find($data['lead_source_id']) : null,
                        (bool) ($data['require_signature'] ?? true),
                        $data['allowed_ips'] ?? [],
                        $user,
                        filled($data['workspace_id'] ?? null) ? Workspace::query()->find($data['workspace_id']) : null,
                    );

                    $this->showCredentials($credentials);
                }),
        ];
    }
}
