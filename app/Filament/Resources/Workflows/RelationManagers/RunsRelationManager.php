<?php

namespace App\Filament\Resources\Workflows\RelationManagers;

use App\Enums\WorkflowRunStatus;
use App\Enums\WorkflowTrigger;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Publications\PublicationResource;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Marketing\Workflows\WorkflowSubjects;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * The leads (or the content, requests, reviews or invoices) going through
 * the workflow, where each is and what happened.
 */
class RunsRelationManager extends RelationManager
{
    protected static string $relationship = 'runs';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return $ownerRecord instanceof Workflow ? ucfirst($ownerRecord->trigger->subjectNoun()) : 'Leads';
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['lead', 'workflow', 'subject']))
            ->defaultSort('started_at', 'desc')
            ->columns([
                TextColumn::make('for')->label(fn (): string => $this->trigger()->isLeadEvent() ? 'Enquiry' : ucfirst((string) str($this->trigger()->subjectNoun())->singular()))
                    ->state(fn (WorkflowRun $record): ?string => $this->name($record))
                    ->placeholder('—')
                    ->description(fn (WorkflowRun $record): ?string => $record->lead !== null && Gate::allows('view', $record->lead) ? $record->lead->customer_name : null)
                    ->url(fn (WorkflowRun $record): ?string => match (true) {
                        $record->lead !== null => Gate::allows('view', $record->lead) ? LeadResource::getUrl('view', ['record' => $record->lead]) : null,
                        $record->subject !== null => Gate::allows('view', $record->subject) ? WorkflowSubjects::url($record->subject) : null,
                        default => null,
                    }),
                TextColumn::make('status')->badge(),
                TextColumn::make('step')->label('Next step')
                    ->formatStateUsing(fn (WorkflowRun $record): string => $record->status === WorkflowRunStatus::Active ? ($record->step + 1).' of '.count($record->workflow->steps ?? []) : '—'),
                TextColumn::make('next_run_at')->label('Due')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—'),
                TextColumn::make('started_at')->label('Started')->dateTime('d M Y, H:i', PublicationResource::timezone()),
                TextColumn::make('end_reason')->label('Ended')->placeholder('—')->wrap(),
            ])
            ->filters([
                SelectFilter::make('status')->options(WorkflowRunStatus::class),
            ])
            ->recordActions([
                Action::make('history')
                    ->icon(Heroicon::OutlinedListBullet)
                    ->color('gray')
                    ->modalHeading(fn (WorkflowRun $record): string => 'History: '.($this->name($record) ?? 'removed'))
                    ->schema([
                        TextEntry::make('history')
                            ->hiddenLabel()
                            ->state(fn (WorkflowRun $record): array => collect($record->history ?? [])->map(fn (array $entry): string => CarbonImmutable::parse($entry['at'])->setTimezone(PublicationResource::timezone())->format('d M Y, H:i').' · '.($entry['step'] === null ? '' : 'Step '.$entry['step'].': ').$entry['note'])->all())
                            ->listWithLineBreaks(),
                    ])
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
            ]);
    }

    /**
     * The lead's reference, or the work in a few words for a member who
     * may see it (its number otherwise).
     */
    private function name(WorkflowRun $record): ?string
    {
        return match (true) {
            $record->lead_id !== null => $record->lead?->reference,
            $record->subject === null => null,
            Gate::allows('view', $record->subject) => WorkflowSubjects::label($record->subject),
            default => ucfirst((string) str($this->trigger()->subjectNoun())->singular()).' #'.$record->subject_id,
        };
    }

    private function trigger(): WorkflowTrigger
    {
        $workflow = $this->getOwnerRecord();
        assert($workflow instanceof Workflow);

        return $workflow->trigger;
    }
}
