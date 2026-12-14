<?php

namespace App\Filament\Resources\MetaLeadForms\Pages;

use App\Filament\Resources\MetaConnections\MetaConnectionResource;
use App\Filament\Resources\MetaLeadForms\MetaLeadFormResource;
use App\Models\MetaLeadForm;
use App\Services\Meta\MetaConnectionManager;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * @property MetaLeadForm $record
 */
class ViewMetaLeadForm extends ViewRecord
{
    protected static string $resource = MetaLeadFormResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backfill')
                ->label('Fetch recent leads')
                ->icon(Heroicon::OutlinedCloudArrowDown)
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('update', $this->record))
                ->modalDescription('Fetches leads Meta still holds for this form, for example after an outage. Leads already in FynnHub are skipped. Meta keeps leads for 90 days.')
                ->schema([
                    TextInput::make('days')->numeric()->minValue(1)->maxValue(90)->default(7)->required(),
                ])
                ->action(fn (array $data, MetaConnectionManager $meta) => MetaConnectionResource::attempt(function () use ($data, $meta): string {
                    abort_unless(Gate::allows('update', $this->record), 403);

                    return $meta->backfill($this->record, (int) $data['days']).' leads queued for fetching';
                })),
            EditAction::make(),
        ];
    }
}
