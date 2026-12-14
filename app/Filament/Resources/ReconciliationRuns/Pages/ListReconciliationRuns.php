<?php

namespace App\Filament\Resources\ReconciliationRuns\Pages;

use App\Filament\Resources\ReconciliationRuns\ReconciliationRunResource;
use App\Jobs\RunLmsReconciliation;
use App\Models\ReconciliationRun;
use App\Services\Audit\AuditLogger;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ListReconciliationRuns extends ListRecords
{
    protected static string $resource = ReconciliationRunResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('runNow')
                ->label('Run now')
                ->icon(Heroicon::OutlinedPlay)
                ->requiresConfirmation()
                ->modalDescription('Compares recently changed LMS leads with FynnHub and corrects any difference. It runs in the background; refresh this page to see the result.')
                ->visible(fn (): bool => Gate::allows('create', ReconciliationRun::class))
                ->action(function (AuditLogger $audit): void {
                    abort_unless(Gate::allows('create', ReconciliationRun::class), 403);

                    RunLmsReconciliation::dispatch(Auth::id());
                    $audit->log('reconciliation.started', 'LMS reconciliation started from the admin panel');

                    Notification::make()->title('Reconciliation started')->success()->send();
                }),
        ];
    }
}
