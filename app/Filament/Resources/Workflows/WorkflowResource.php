<?php

namespace App\Filament\Resources\Workflows;

use App\Enums\Feature;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\Sentiment;
use App\Enums\WorkflowStatus;
use App\Enums\WorkflowTrigger;
use App\Filament\Resources\AudienceSegments\AudienceSegmentResource;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Workflows\Pages\CreateWorkflow;
use App\Filament\Resources\Workflows\Pages\EditWorkflow;
use App\Filament\Resources\Workflows\Pages\ListWorkflows;
use App\Filament\Resources\Workflows\Pages\ViewWorkflow;
use App\Filament\Resources\Workflows\RelationManagers\RunsRelationManager;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Marketing\AudienceResolver;
use App\Services\Marketing\Workflows\WorkflowDefinition;
use App\Services\Marketing\Workflows\WorkflowSubjects;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Arr;
use Livewire\Component as Livewire;
use UnitEnum;

/**
 * Workflows: automated follow-up for a client's leads, started by an
 * event and run step by step (wait, send, check, notify); or reminders
 * about the agency's work for the client (content approved, a request or
 * invoice past its due date, a review received), which wait and notify.
 */
class WorkflowResource extends Resource
{
    protected static ?string $model = Workflow::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 11;

    protected static ?string $navigationLabel = 'Workflows';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::MarketingAutomation) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->required()
                            ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions()))
                            ->live()
                            ->disabledOn('edit'),
                        TextInput::make('name')->required()->maxLength(150),
                        Textarea::make('description')->maxLength(500)->rows(2)->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('When it starts')
                    ->schema([
                        Select::make('trigger')
                            ->options(fn (): array => self::triggerOptions())
                            ->enum(WorkflowTrigger::class)
                            ->default(WorkflowTrigger::LeadReceived->value)
                            ->required()
                            ->live()
                            ->helperText(fn (Get $get): ?string => self::trigger($get)?->isLeadEvent() === false
                                ? 'Only waits and notifications to the team.'.(self::trigger($get)->isTimed() ? ' Starts for '.self::trigger($get)->subjectNoun().' that pass their due date after the workflow is switched on.' : '')
                                : null),
                        Select::make('trigger_value')
                            ->label(fn (Get $get): string => match (self::trigger($get)) {
                                WorkflowTrigger::OutcomeRecorded => 'Outcome',
                                WorkflowTrigger::ReviewReceived => 'Sentiment',
                                default => 'Step',
                            })
                            ->options(fn (Get $get): array => match (self::trigger($get)) {
                                WorkflowTrigger::OutcomeRecorded => self::labels(LmsOutcome::cases()),
                                WorkflowTrigger::ReviewReceived => self::labels(Sentiment::cases()),
                                default => self::labels(LmsMilestone::cases()),
                            })
                            ->placeholder(fn (Get $get): string => match (self::trigger($get)) {
                                WorkflowTrigger::OutcomeRecorded => 'Any outcome',
                                WorkflowTrigger::ReviewReceived => 'Any review',
                                default => 'Choose a step',
                            })
                            ->required(fn (Get $get): bool => self::trigger($get) === WorkflowTrigger::MilestoneReached)
                            ->visible(fn (Get $get): bool => in_array(self::trigger($get), [WorkflowTrigger::MilestoneReached, WorkflowTrigger::OutcomeRecorded, WorkflowTrigger::ReviewReceived], true)),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make('Only for leads that match')
                    ->description('Leave empty for every lead of this client. Checked when the workflow starts for a lead; each lead goes through a workflow once.')
                    ->statePath('entry_rules')
                    ->schema(AudienceSegmentResource::ruleFields())
                    ->columns(3)
                    ->collapsible()
                    ->visible(fn (Get $get): bool => self::trigger($get)?->isLeadEvent() ?? true)
                    ->columnSpanFull(),
                Section::make('Leave early when the lead matches')
                    ->description('The goal, for example a step reached or any outcome. Checked before every step. Leave empty to always finish.')
                    ->statePath('exit_rules')
                    ->schema(AudienceSegmentResource::ruleFields())
                    ->columns(3)
                    ->collapsible()
                    ->collapsed()
                    ->visible(fn (Get $get): bool => self::trigger($get)?->isLeadEvent() ?? true)
                    ->columnSpanFull(),
                Builder::make('steps')
                    ->label('Steps')
                    ->helperText(fn (Get $get): string => self::trigger($get)?->isLeadEvent() === false
                        ? 'Run in order. Before each step the workflow ends if its reason has passed, for example the invoice is paid or the review answered.'
                        : 'Run in order. Steps are numbered so a condition can jump forward to one.')
                    ->blocks(fn (Get $get): array => self::trigger($get)?->isLeadEvent() === false
                        ? [self::waitBlock(), self::notifyBlock()]
                        : [self::waitBlock(), self::sendBlock(), self::conditionBlock(), self::notifyBlock()])
                    ->minItems(1)
                    ->maxItems(WorkflowDefinition::MaxSteps)
                    ->blockNumbers()
                    ->collapsible()
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    private static function waitBlock(): Block
    {
        return Block::make('wait')
            ->label('Wait')
            ->icon(Heroicon::OutlinedClock)
            ->schema([
                TextInput::make('amount')->integer()->minValue(1)->required(),
                Select::make('unit')->options(['minutes' => 'Minutes', 'hours' => 'Hours', 'days' => 'Days'])->default('days')->required(),
            ])
            ->columns(2);
    }

    private static function sendBlock(): Block
    {
        return Block::make('send')
            ->label('Send a message')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->schema([
                Select::make('message_template_id')
                    ->label('Template')
                    ->options(fn (Livewire $livewire): array => self::templateOptions($livewire))
                    ->required()
                    ->helperText('Marketing templates go only to people who agreed to marketing, within the weekly limit; texts wait for the daytime.'),
            ]);
    }

    private static function conditionBlock(): Block
    {
        return Block::make('condition')
            ->label('Check a condition')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->schema([
                Section::make('The lead matches')
                    ->statePath('rules')
                    ->schema(AudienceSegmentResource::ruleFields())
                    ->columns(3)
                    ->columnSpanFull(),
                Select::make('then')->label('If it matches')->options(self::JumpOptions)->default('next')->required()->live(),
                TextInput::make('then_step')->label('Go to step')->integer()->minValue(2)->required()
                    ->visible(fn (Get $get): bool => $get('then') === 'jump'),
                Select::make('else')->label('If not')->options(self::JumpOptions)->default('stop')->required()->live(),
                TextInput::make('else_step')->label('Go to step')->integer()->minValue(2)->required()
                    ->visible(fn (Get $get): bool => $get('else') === 'jump'),
            ])
            ->columns(2);
    }

    private static function notifyBlock(): Block
    {
        return Block::make('notify')
            ->label('Notify the team')
            ->icon(Heroicon::OutlinedBell)
            ->schema([
                Select::make('user_ids')
                    ->label('Team members')
                    ->multiple()
                    ->options(fn (Livewire $livewire): array => self::memberOptions($livewire))
                    ->required()
                    ->helperText(function (Livewire $livewire): string {
                        $trigger = self::formTrigger($livewire);

                        return $trigger->isLeadEvent()
                            ? 'Shown in their notifications with a link to the lead. Only members who can see this client\'s leads.'
                            : 'Shown in their notifications with a link to the '.str($trigger->subjectNoun())->singular().'. Only members who can see this client\'s '.$trigger->subjectNoun().'.';
                    }),
                Textarea::make('message')->required()->maxLength(500)->rows(2),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('status')->badge(),
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('trigger')->label('Starts when')
                            ->formatStateUsing(fn (Workflow $record): string => self::describeTrigger($record)),
                        TextEntry::make('activated_at')->label('Switched on')->since()->placeholder('Not yet'),
                        TextEntry::make('description')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('entry_rules')->label('Only for leads that match')
                            ->state(fn (Workflow $record): array => AudienceResolver::describe($record->entry_rules ?? []))
                            ->visible(fn (Workflow $record): bool => $record->trigger->isLeadEvent())
                            ->listWithLineBreaks()->bulleted()->columnSpan(2),
                        TextEntry::make('exit_rules')->label('Leaves early when')
                            ->state(fn (Workflow $record): array => filled($record->exit_rules) ? AudienceResolver::describe($record->exit_rules) : ['Never: every lead finishes'])
                            ->visible(fn (Workflow $record): bool => $record->trigger->isLeadEvent())
                            ->listWithLineBreaks()->bulleted()->columnSpan(2),
                        TextEntry::make('ends_when')->label('Ends early when')
                            ->state(fn (Workflow $record): string => self::endsWhen($record->trigger))
                            ->visible(fn (Workflow $record): bool => ! $record->trigger->isLeadEvent())
                            ->columnSpan(4),
                        TextEntry::make('steps')->label('Steps')
                            ->state(fn (Workflow $record): array => collect($record->steps)->values()->map(fn (array $step, int $index): string => ($index + 1).'. '.WorkflowDefinition::describe($step))->all())
                            ->listWithLineBreaks()
                            ->columnSpanFull(),
                    ])
                    ->columns(4),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (EloquentBuilder $query) => $query->with('workspace')->withCount(['runs', 'runs as active_runs_count' => fn (EloquentBuilder $query) => $query->where('status', 'active')]))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (Workflow $record): string => self::describeTrigger($record)),
                TextColumn::make('status')->badge(),
                TextColumn::make('active_runs_count')->label('In progress')->numeric(),
                TextColumn::make('runs_count')->label('Started')->numeric(),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
            ])
            ->filters([
                SelectFilter::make('status')->options(WorkflowStatus::class),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * @var array<string, string>
     */
    public const array JumpOptions = ['next' => 'Continue', 'stop' => 'End the workflow', 'jump' => 'Jump to a later step'];

    /**
     * Builder items (type and data) as stored steps.
     *
     * @param  array<array-key, mixed>  $items
     * @return list<array<string, mixed>>
     */
    public static function stepsFromBuilder(array $items): array
    {
        return array_values(array_map(function (array $item): array {
            $data = (array) ($item['data'] ?? []);

            if ($item['type'] === 'condition') {
                foreach (['then', 'else'] as $branch) {
                    $data[$branch] = ($data[$branch] ?? null) === 'jump' ? (int) ($data[$branch.'_step'] ?? 0) : ($data[$branch] ?? null);
                    unset($data[$branch.'_step']);
                }
            }

            return ['type' => $item['type'], ...$data];
        }, $items));
    }

    /**
     * Stored steps as builder items.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    public static function stepsToBuilder(array $steps): array
    {
        return array_map(function (array $step): array {
            $data = Arr::except($step, 'type');

            if ($step['type'] === 'condition') {
                foreach (['then', 'else'] as $branch) {
                    if (is_int($data[$branch] ?? null)) {
                        $data[$branch.'_step'] = $data[$branch];
                        $data[$branch] = 'jump';
                    }
                }
            }

            return ['type' => (string) $step['type'], 'data' => $data];
        }, $steps);
    }

    public static function describeTrigger(Workflow $workflow): string
    {
        return match ($workflow->trigger) {
            WorkflowTrigger::LeadReceived => 'A new lead arrives',
            WorkflowTrigger::MilestoneReached => 'A lead reaches "'.(LmsMilestone::tryFrom((string) $workflow->trigger_value)?->getLabel() ?? $workflow->trigger_value).'"',
            WorkflowTrigger::OutcomeRecorded => $workflow->trigger_value === null ? 'A lead gets any outcome' : 'A lead gets the outcome "'.(LmsOutcome::tryFrom($workflow->trigger_value)?->getLabel() ?? $workflow->trigger_value).'"',
            WorkflowTrigger::ReviewReceived => $workflow->trigger_value === null ? 'Any review arrives' : 'A '.mb_strtolower(Sentiment::tryFrom($workflow->trigger_value)?->getLabel() ?? $workflow->trigger_value).' review arrives',
            default => $workflow->trigger->getLabel(),
        };
    }

    /**
     * When a workflow about the agency's work stops before its last step.
     */
    public static function endsWhen(WorkflowTrigger $trigger): string
    {
        return match ($trigger) {
            WorkflowTrigger::ContentApproved => 'The content is archived or goes back into production',
            WorkflowTrigger::RequestOverdue => 'The request is resolved or closed, or gets a later due date',
            WorkflowTrigger::ReviewReceived => 'The review is answered or needs no reply',
            WorkflowTrigger::InvoiceOverdue => 'The invoice is paid or voided',
            default => 'Never',
        };
    }

    /**
     * The triggers the organization's plan allows.
     *
     * @return array<string, string>
     */
    private static function triggerOptions(): array
    {
        $subjects = app(WorkflowSubjects::class);

        return collect(WorkflowTrigger::cases())
            ->filter(fn (WorkflowTrigger $trigger): bool => $trigger->isLeadEvent() || $subjects->allows($trigger))
            ->mapWithKeys(fn (WorkflowTrigger $trigger): array => [$trigger->value => $trigger->getLabel()])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function templateOptions(Livewire $livewire): array
    {
        return MessageTemplate::query()
            ->where('workspace_id', self::workspaceId($livewire))
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (MessageTemplate $template): array => [$template->id => $template->name.' ('.$template->channel->getLabel().', '.mb_strtolower($template->purpose->getLabel()).')'])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function memberOptions(Livewire $livewire): array
    {
        $workspaceId = self::workspaceId($livewire);

        return $workspaceId === 0 ? [] : WorkflowDefinition::notifiableMembers($workspaceId, self::formTrigger($livewire)->recipientPermission())
            ->mapWithKeys(fn (User $user): array => [$user->id => $user->name])
            ->all();
    }

    private static function workspaceId(Livewire $livewire): int
    {
        return (int) (data_get($livewire, 'data.workspace_id') ?? data_get($livewire, 'record.workspace_id') ?? 0);
    }

    private static function formTrigger(Livewire $livewire): WorkflowTrigger
    {
        $trigger = data_get($livewire, 'data.trigger') ?? data_get($livewire, 'record.trigger');

        return ($trigger instanceof WorkflowTrigger ? $trigger : WorkflowTrigger::tryFrom((string) $trigger)) ?? WorkflowTrigger::LeadReceived;
    }

    private static function trigger(Get $get): ?WorkflowTrigger
    {
        $trigger = $get('trigger');

        return $trigger instanceof WorkflowTrigger ? $trigger : WorkflowTrigger::tryFrom((string) $trigger);
    }

    /**
     * @param  list<LmsMilestone>|list<LmsOutcome>|list<Sentiment>  $cases
     * @return array<string, string>
     */
    private static function labels(array $cases): array
    {
        return collect($cases)->mapWithKeys(fn (LmsMilestone|LmsOutcome|Sentiment $case): array => [$case->value => $case->getLabel()])->all();
    }

    public static function getRelations(): array
    {
        return [
            'runs' => RunsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWorkflows::route('/'),
            'create' => CreateWorkflow::route('/create'),
            'view' => ViewWorkflow::route('/{record}'),
            'edit' => EditWorkflow::route('/{record}/edit'),
        ];
    }
}
