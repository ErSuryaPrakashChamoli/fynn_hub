<?php

namespace App\Filament\Resources\ClientReports\Pages;

use App\Filament\Resources\ClientReports\ClientReportResource;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Support\DomainRules;
use App\Models\ClientReport;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientReports;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

class ListClientReports extends ListRecords
{
    protected static string $resource = ClientReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('prepare')
                ->label('Prepare report')
                ->icon(Heroicon::OutlinedPlus)
                ->authorize('create')
                ->schema([
                    Select::make('workspace_id')
                        ->label(fn (): string => ClientReportResource::workspaceLabel())
                        ->options(fn (): array => ClientRequestResource::workspaceOptions())
                        ->required(),
                    Select::make('month')
                        ->options(fn (): array => self::months())
                        ->default(fn (): string => array_keys(self::months())[1])
                        ->required(),
                ])
                ->modalDescription('The month\'s figures, and the month before\'s, are taken from the records now. You write the summary next; the client sees the report once you publish it.')
                ->modalSubmitActionLabel('Prepare')
                ->action(function (array $data): void {
                    $user = Auth::user();
                    assert($user instanceof User);

                    $report = DomainRules::attempt(fn (): ClientReport => app(ClientReports::class)->prepare(
                        Workspace::query()->findOrFail($data['workspace_id']),
                        CarbonImmutable::parse($data['month'], TenantContext::timezone()),
                        $user,
                    ));

                    $this->redirect(ClientReportResource::getUrl('view', ['record' => $report]));
                }),
        ];
    }

    /**
     * This month and the eleven before it, newest first, as Y-m-01 => label.
     *
     * @return array<string, string>
     */
    private static function months(): array
    {
        $month = CarbonImmutable::now(TenantContext::timezone())->startOfMonth();

        return collect(range(0, 11))
            ->mapWithKeys(fn (int $back): array => [$month->subMonthsNoOverflow($back)->toDateString() => $month->subMonthsNoOverflow($back)->format('F Y')])
            ->all();
    }
}
