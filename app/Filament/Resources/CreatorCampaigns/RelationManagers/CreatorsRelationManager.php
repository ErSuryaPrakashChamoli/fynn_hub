<?php

namespace App\Filament\Resources\CreatorCampaigns\RelationManagers;

use App\Enums\CreatorBriefStatus;
use App\Enums\CreatorCollaborationStatus;
use App\Filament\Support\DomainRules;
use App\Models\Creator;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\Invoice;
use App\Models\User;
use App\Models\UtmLink;
use App\Services\Creators\CreatorBriefs;
use App\Services\Creators\CreatorCampaignReport;
use App\Services\Creators\CreatorCampaigns;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The creators in a campaign: what was agreed and paid, their tracking
 * link, and what their content and leads came to.
 */
class CreatorsRelationManager extends RelationManager
{
    protected static string $relationship = 'collaborations';

    protected static ?string $title = 'Creators';

    /**
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $results = null;

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Textarea::make('terms')->label('Agreed terms')->maxLength(5000)->helperText('What they deliver, usage rights, exclusivity, payment schedule.')->columnSpanFull(),
                Textarea::make('notes')->maxLength(2000)->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        $campaign = $this->campaign();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('creator'))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('creator.name')
                    ->label('Creator')
                    ->description(fn (CreatorCollaboration $record): string => $record->creator->platform->getLabel().' · @'.$record->creator->handle.($record->creator->followers === null ? '' : ' · '.number_format($record->creator->followers).' followers')),
                TextColumn::make('status')->badge(),
                TextColumn::make('fee')->label('Agreed fee')->money($campaign->currency, locale: 'en_IN')->placeholder('—')
                    ->description(fn (CreatorCollaboration $record): ?string => $record->signed_on === null ? null : 'Signed '.$record->signed_on->format('d M Y')),
                TextColumn::make('amount_paid')->label('Paid')->money($campaign->currency, locale: 'en_IN'),
                TextColumn::make('brief_sent_version')
                    ->label('Brief')
                    ->state(fn (CreatorCollaboration $record): string => $record->brief_sent_version === null ? 'Not sent' : "Version {$record->brief_sent_version} sent")
                    ->description(fn (CreatorCollaboration $record): ?string => $record->brief_sent_at?->setTimezone(TenantContext::timezone())->format('d M Y'))
                    ->color(fn (CreatorCollaboration $record): ?string => $record->brief_sent_version !== null && $record->brief_sent_version < $campaign->brief_version ? 'warning' : null)
                    ->tooltip(fn (CreatorCollaboration $record): ?string => $record->brief_sent_version !== null && $record->brief_sent_version < $campaign->brief_version ? 'The brief has changed since.' : null),
                TextColumn::make('content')->state(fn (CreatorCollaboration $record): string => $this->result($record, 'published').' of '.$this->result($record, 'content').' published'),
                TextColumn::make('views')->state(fn (CreatorCollaboration $record): int => (int) $this->result($record, 'views'))->numeric(),
                TextColumn::make('leads')->state(fn (CreatorCollaboration $record): int => (int) $this->result($record, 'leads'))->numeric()
                    ->description(fn (CreatorCollaboration $record): string => $this->result($record, 'qualified').' qualified'),
                TextColumn::make('cpl')->label('Cost per lead')->state(fn (CreatorCollaboration $record): ?float => $this->result($record, 'cpl'))->money($campaign->currency, locale: 'en_IN')->placeholder('—'),
                TextColumn::make('tracking_code')
                    ->label('Tracking link')
                    ->state(fn (CreatorCollaboration $record): string => $this->link($record) ?? $record->tracking_code)
                    ->description(fn (CreatorCollaboration $record): ?string => $campaign->landing_url === null ? 'Add a landing page to the campaign for a full link' : null)
                    ->limit(40)
                    ->copyable(),
            ])
            ->headerActions([
                Action::make('addCreator')
                    ->label('Add creator')
                    ->icon(Heroicon::OutlinedUserPlus)
                    ->visible(fn (): bool => $campaign->status->isOpen() && Gate::allows('create', CreatorCollaboration::class))
                    ->schema([
                        Select::make('creator_id')
                            ->label('Creator')
                            ->options(fn (): array => Creator::query()
                                ->where('is_active', true)
                                ->whereNotIn('id', $campaign->collaborations()->select('creator_id'))
                                ->orderBy('name')
                                ->get()
                                ->mapWithKeys(fn (Creator $creator): array => [$creator->getKey() => "{$creator->name} (@{$creator->handle}, {$creator->platform->getLabel()})"])
                                ->all())
                            ->searchable()
                            ->required(),
                        TextInput::make('fee')->label('Proposed fee')->numeric()->minValue(0)->maxValue(999_999_999)->prefix($campaign->currency),
                        TextInput::make('tracking_code')->maxLength(50)->placeholder('Made from their handle')->helperText('The UTM content of their link.'),
                        Textarea::make('terms')->label('Terms discussed')->maxLength(5000),
                    ])
                    ->action(function (array $data) use ($campaign): void {
                        $creator = Creator::query()->findOrFail($data['creator_id']);
                        DomainRules::attempt(fn () => app(CreatorCampaigns::class)->addCreator($campaign, $creator, $data, $this->user()));
                        Notification::make()->title("{$creator->name} added")->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('sendBrief')
                    ->label('Mark brief sent')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->visible(fn (CreatorCollaboration $record): bool => $campaign->status->isOpen()
                        && $campaign->brief_status === CreatorBriefStatus::Approved
                        && $record->brief_sent_version !== $campaign->brief_version
                        && ! in_array($record->status, [CreatorCollaborationStatus::Declined, CreatorCollaborationStatus::Cancelled], true)
                        && Gate::allows('update', $record))
                    ->requiresConfirmation()
                    ->modalDescription(fn (CreatorCollaboration $record): string => "Records that {$record->creator->name} was sent version {$campaign->brief_version} of the approved brief, with its files.")
                    ->action(function (CreatorCollaboration $record) use ($campaign): void {
                        DomainRules::attempt(fn () => app(CreatorBriefs::class)->markSent($record, $this->user()));
                        Notification::make()->title("Version {$campaign->brief_version} of the brief sent to {$record->creator->name}")->success()->send();
                    }),
                Action::make('changeStatus')
                    ->label('Change status')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (CreatorCollaboration $record): bool => $campaign->status->isOpen() && Gate::allows('update', $record))
                    ->fillForm(fn (CreatorCollaboration $record): array => ['fee' => $record->fee, 'signed_on' => CarbonImmutable::today(TenantContext::timezone())->toDateString(), 'terms' => $record->terms])
                    ->schema(fn (CreatorCollaboration $record): array => [
                        Select::make('status')
                            ->options(collect($record->status->nextStatuses())->mapWithKeys(fn (CreatorCollaborationStatus $status): array => [$status->value => $status->getLabel()])->all())
                            ->required()
                            ->live(),
                        TextInput::make('fee')->label('Agreed fee')->numeric()->minValue(0)->maxValue(999_999_999)->prefix($campaign->currency)
                            ->visible(fn (Get $get): bool => $this->isSigning($record, $get('status')))
                            ->required(fn (Get $get): bool => $this->isSigning($record, $get('status'))),
                        DatePicker::make('signed_on')->label('Contract signed on')
                            ->visible(fn (Get $get): bool => $this->isSigning($record, $get('status')))
                            ->required(fn (Get $get): bool => $this->isSigning($record, $get('status'))),
                        Textarea::make('terms')->label('Agreed terms')->maxLength(5000)
                            ->visible(fn (Get $get): bool => $this->isSigning($record, $get('status'))),
                    ])
                    ->action(function (CreatorCollaboration $record, array $data): void {
                        DomainRules::attempt(fn () => app(CreatorCampaigns::class)->changeCollaborationStatus($record, CreatorCollaborationStatus::from($data['status']), $data, $this->user()));
                        Notification::make()->title("{$record->creator->name} is now {$record->status->getLabel()}")->success()->send();
                    }),
                Action::make('recordPayment')
                    ->label('Record payment')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->visible(fn (CreatorCollaboration $record): bool => $record->status->isCommitted() && Invoice::toMinor($record->amount_paid) < Invoice::toMinor($record->fee) && Gate::allows('update', $record))
                    ->schema(fn (CreatorCollaboration $record): array => [
                        TextInput::make('amount')->numeric()->required()->minValue(0.01)->maxValue((Invoice::toMinor($record->fee) - Invoice::toMinor($record->amount_paid)) / 100)->prefix($campaign->currency),
                        DatePicker::make('paid_on')->label('Paid on')->required()->default(fn (): string => CarbonImmutable::today(TenantContext::timezone())->toDateString()),
                    ])
                    ->modalDescription('Payments to the creator are recorded here; record the expense under Finance too if it is billed to the client.')
                    ->action(function (CreatorCollaboration $record, array $data): void {
                        DomainRules::attempt(fn () => app(CreatorCampaigns::class)->recordPayment($record, $data['amount'], $data['paid_on'], $this->user()));
                        Notification::make()->title('Payment recorded')->success()->send();
                    }),
                EditAction::make()->label('Terms and notes')->visible(fn (CreatorCollaboration $record): bool => $campaign->status->isOpen() && Gate::allows('update', $record)),
            ])
            ->emptyStateHeading('No creators in this campaign')
            ->emptyStateDescription('Add creators from your creator database, then sign them with the agreed fee.');
    }

    /**
     * The creator's link with the campaign's and their own tracking codes,
     * when the campaign has a landing page.
     */
    private function link(CreatorCollaboration $collaboration): ?string
    {
        $campaign = $this->campaign();

        return $campaign->landing_url === null ? null : UtmLink::build($campaign->landing_url, [
            'utm_source' => $collaboration->creator->platform->value,
            'utm_medium' => 'creator',
            'utm_campaign' => $campaign->tracking_code,
            'utm_content' => $collaboration->tracking_code,
        ]);
    }

    private function isSigning(CreatorCollaboration $collaboration, mixed $status): bool
    {
        return $status === CreatorCollaborationStatus::Contracted->value && $collaboration->status !== CreatorCollaborationStatus::Completed;
    }

    private function result(CreatorCollaboration $collaboration, string $key): mixed
    {
        $this->results ??= app(CreatorCampaignReport::class)->creators($this->campaign())
            ->mapWithKeys(fn (array $row): array => [$row['collaboration']->getKey() => $row])
            ->all();

        return $this->results[$collaboration->getKey()][$key] ?? null;
    }

    private function campaign(): CreatorCampaign
    {
        $campaign = $this->getOwnerRecord();
        assert($campaign instanceof CreatorCampaign);

        return $campaign;
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
