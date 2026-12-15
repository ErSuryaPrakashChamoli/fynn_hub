<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Schemas\ManualLeadForm;
use App\Filament\Support\DomainRules;
use App\Models\Lead;
use App\Models\User;
use App\Services\Intake\IntakeResult;
use App\Services\Intake\ManualLeadEntry;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ListLeads extends ListRecords
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('enterLead')
                ->label('Add lead')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Add a lead taken by phone, in person or at an event')
                ->modalDescription('It goes through intake like any other lead: a repeat enquiry is added to the customer\'s open lead, and the source\'s review and LMS rules apply.')
                ->modalSubmitActionLabel('Add lead')
                ->modalWidth('4xl')
                ->visible(fn (): bool => Gate::allows('enter', Lead::class))
                ->schema(ManualLeadForm::components())
                ->action(function (array $data, ManualLeadEntry $entry): void {
                    abort_unless(Gate::allows('enter', Lead::class), 403);

                    /** @var User $user */
                    $user = Auth::user();

                    /** @var IntakeResult $result */
                    $result = DomainRules::attempt(fn (): IntakeResult => $entry->record($data, $user));
                    $lead = $result->lead;

                    Notification::make()
                        ->title($result->created ? "Lead {$lead->reference} added" : "Added to the open lead {$lead->reference}")
                        ->body($result->created
                            ? 'Status: '.$lead->distribution_status->getLabel().'.'
                            : 'The customer already had an open lead for this product, so the enquiry was recorded on it.')
                        ->success()
                        ->send();

                    $this->redirect(LeadResource::getUrl('view', ['record' => $lead]));
                }),
        ];
    }
}
