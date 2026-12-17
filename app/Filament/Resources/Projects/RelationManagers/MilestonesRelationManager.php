<?php

namespace App\Filament\Resources\Projects\RelationManagers;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\DomainRules;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\User;
use App\Services\Delivery\Projects;
use App\Services\Platform\Entitlements;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The project's milestones. A completed milestone with an amount can be
 * invoiced once, as a draft for the client.
 */
class MilestonesRelationManager extends RelationManager
{
    protected static string $relationship = 'milestones';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(200)->columnSpanFull(),
                DatePicker::make('due_on')->label('Due on'),
                TextInput::make('amount')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(9_999_999_999)
                    ->helperText('What the client pays when it is reached; leave empty if not billed separately.'),
                TextInput::make('position')->integer()->minValue(0)->default(fn (): int => (int) $this->getOwnerRecord()->milestones()->max('position') + 1),
            ])
            ->columns(3);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('invoice'))
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->wrap(),
                TextColumn::make('due_on')->label('Due')->date('d M Y')->placeholder('—')
                    ->color(fn (ProjectMilestone $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('amount')->money(fn (): string => $this->project()->currency ?? 'INR')->placeholder('—'),
                TextColumn::make('state')
                    ->label('Status')
                    ->state(fn (ProjectMilestone $record): string => match (true) {
                        $record->isInvoiced() => 'Invoiced',
                        $record->isCompleted() => 'Completed',
                        $record->isOverdue() => 'Overdue',
                        default => 'Open',
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Invoiced', 'Completed' => 'success',
                        'Overdue' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('invoice.number')->label('Invoice')->placeholder(fn (ProjectMilestone $record): string => $record->isInvoiced() ? 'Draft' : '—'),
            ])
            ->headerActions([
                CreateAction::make()->label('Add milestone'),
            ])
            ->recordActions([
                Action::make('complete')
                    ->label('Mark reached')
                    ->icon(Heroicon::OutlinedFlag)
                    ->color('success')
                    ->authorize('update')
                    ->visible(fn (ProjectMilestone $record): bool => ! $record->isCompleted())
                    ->action(fn (ProjectMilestone $record) => DomainRules::attempt(fn () => app(Projects::class)->completeMilestone($record, $this->actor()))),
                Action::make('invoice')
                    ->label('Invoice')
                    ->icon(Heroicon::OutlinedDocumentCurrencyRupee)
                    ->requiresConfirmation()
                    ->modalDescription('Creates a draft invoice for the client with this milestone\'s amount. Check and issue it under Finance → Invoices.')
                    ->visible(fn (ProjectMilestone $record): bool => $record->isCompleted() && ! $record->isInvoiced() && $this->mayInvoice())
                    ->action(function (ProjectMilestone $record): void {
                        abort_unless($this->mayInvoice(), 403);

                        $invoice = DomainRules::attempt(fn (): Invoice => app(Projects::class)->invoiceMilestone($record, $this->actor()));

                        Notification::make()
                            ->title('Draft invoice created')
                            ->success()
                            ->actions([Action::make('open')->label('Open the invoice')->url(InvoiceResource::getUrl('edit', ['record' => $invoice]))])
                            ->send();
                    }),
                Action::make('reopen')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (ProjectMilestone $record): bool => $record->isCompleted() && ! $record->isInvoiced())
                    ->action(fn (ProjectMilestone $record) => DomainRules::attempt(fn () => app(Projects::class)->reopenMilestone($record, $this->actor()))),
                EditAction::make()->visible(fn (ProjectMilestone $record): bool => ! $record->isInvoiced()),
                DeleteAction::make()->visible(fn (ProjectMilestone $record): bool => ! $record->isInvoiced()),
            ]);
    }

    private function project(): Project
    {
        $project = $this->getOwnerRecord();
        assert($project instanceof Project);

        return $project;
    }

    private function actor(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }

    private function mayInvoice(): bool
    {
        return app(Entitlements::class)->allows(Feature::Finance) && $this->actor()->hasPermission(Permission::ManageFinance);
    }
}
