<?php

namespace App\Filament\Resources\CreatorCampaigns\RelationManagers;

use App\Enums\ContentFormat;
use App\Enums\CreatorCollaborationStatus;
use App\Enums\CreatorDeliverableStatus;
use App\Enums\CreatorDraftReview;
use App\Enums\CreatorFileKind;
use App\Enums\CreatorPlatform;
use App\Filament\Support\CreatorFileUploads;
use App\Filament\Support\DomainRules;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorDeliverable;
use App\Models\CreatorFile;
use App\Models\User;
use App\Services\Creators\CreatorCampaigns;
use App\Services\Creators\CreatorContentReviews;
use App\Services\Creators\CreatorFiles;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The content creators owe in a campaign, from plan to published: drafts
 * the creator sends are reviewed (approved only once their malware scan
 * passes), then the published link and the figures as reported by the
 * creator and as checked by a member.
 */
class ContentRelationManager extends RelationManager
{
    protected static string $relationship = 'deliverables';

    protected static ?string $title = 'Content';

    /**
     * The formats creators deliver.
     */
    private const array Formats = [ContentFormat::Post, ContentFormat::Carousel, ContentFormat::Reel, ContentFormat::Video, ContentFormat::Story, ContentFormat::Article, ContentFormat::Other];

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $campaign = $this->campaign();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['collaboration.creator', 'latestDraft']))
            ->defaultSort('due_on')
            ->columns([
                TextColumn::make('title')
                    ->description(fn (CreatorDeliverable $record): string => $record->collaboration->creator->name.' · '.$record->platform->getLabel().' · '.$record->format->getLabel())
                    ->wrap(),
                TextColumn::make('due_on')->label('Due')->date('d M Y')->placeholder('—')
                    ->color(fn (CreatorDeliverable $record): ?string => $record->due_on !== null && $record->status !== CreatorDeliverableStatus::Published && $record->due_on->toDateString() < CarbonImmutable::today(TenantContext::timezone())->toDateString() ? 'danger' : null),
                TextColumn::make('status')->badge(),
                TextColumn::make('draft')
                    ->label('Latest draft')
                    ->state(fn (CreatorDeliverable $record): ?string => $record->latestDraft === null ? null : "Draft {$record->latestDraft->version} · ".($record->latestDraft->review_status?->getLabel() ?? '—'))
                    ->description(fn (CreatorDeliverable $record): ?string => $record->latestDraft === null ? null : 'Malware scan: '.$record->latestDraft->scanStatus()->getLabel())
                    ->color(fn (CreatorDeliverable $record): ?string => $record->latestDraft?->review_status?->getColor())
                    ->placeholder('No draft'),
                TextColumn::make('published_url')->label('Link')->limit(30)->url(fn (CreatorDeliverable $record): ?string => $record->published_url, shouldOpenInNewTab: true)->placeholder('—')
                    ->description(fn (CreatorDeliverable $record): ?string => $record->published_on?->format('d M Y')),
                ...array_map(fn (string $metric): TextColumn => TextColumn::make($metric)
                    ->state(fn (CreatorDeliverable $record): ?int => $record->isVerified() ? $record->{'verified_'.$metric} : $record->{'reported_'.$metric})
                    ->numeric()
                    ->placeholder('—')
                    ->description(fn (CreatorDeliverable $record): ?string => $this->source($record, $metric)), CreatorDeliverable::Metrics),
            ])
            ->headerActions([
                Action::make('plan')
                    ->label('Plan content')
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => $campaign->status->isOpen() && Gate::allows('create', CreatorDeliverable::class))
                    ->schema([
                        Select::make('creator_collaboration_id')
                            ->label('Creator')
                            ->options(fn (): array => $campaign->collaborations()
                                ->whereNotIn('status', [CreatorCollaborationStatus::Declined, CreatorCollaborationStatus::Cancelled])
                                ->with('creator')
                                ->get()
                                ->mapWithKeys(fn (CreatorCollaboration $collaboration): array => [$collaboration->getKey() => $collaboration->creator->name])
                                ->all())
                            ->required(),
                        TextInput::make('title')->required()->maxLength(150)->placeholder('e.g. Reel: how a gold loan works'),
                        Select::make('format')->options(collect(self::Formats)->mapWithKeys(fn (ContentFormat $format): array => [$format->value => $format->getLabel()])->all())->required(),
                        Select::make('platform')->options(CreatorPlatform::class)->placeholder('Their main platform'),
                        DatePicker::make('due_on')->label('Due'),
                    ])
                    ->action(function (array $data) use ($campaign): void {
                        $collaboration = $campaign->collaborations()->findOrFail($data['creator_collaboration_id']);
                        DomainRules::attempt(fn () => app(CreatorCampaigns::class)->addDeliverable($collaboration, array_filter($data, fn (mixed $value): bool => filled($value)), $this->user()));
                        Notification::make()->title('Content planned')->success()->send();
                    }),
            ])
            ->recordActions([
                $this->submitDraftAction(),
                $this->reviewDraftAction(),
                CreatorFileUploads::downloadAction('downloadDraft', 'Download draft', fn (CreatorDeliverable $record): ?CreatorFile => $record->latestDraft),
                $this->draftHistoryAction(),
                Action::make('changeStatus')
                    ->label('Change status')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (CreatorDeliverable $record): bool => $campaign->status->isOpen() && $record->status->manualNextStatuses() !== [] && Gate::allows('update', $record))
                    ->schema(fn (CreatorDeliverable $record): array => [
                        Select::make('status')
                            ->options(collect($record->status->manualNextStatuses())->mapWithKeys(fn (CreatorDeliverableStatus $status): array => [$status->value => $status->getLabel()])->all())
                            ->required(),
                    ])
                    ->action(function (CreatorDeliverable $record, array $data): void {
                        DomainRules::attempt(fn () => app(CreatorCampaigns::class)->changeDeliverableStatus($record, CreatorDeliverableStatus::from($data['status']), $this->user()));
                        Notification::make()->title('"'.$record->title.'" is now '.$record->status->getLabel())->success()->send();
                    }),
                Action::make('publish')
                    ->label('Mark published')
                    ->icon(Heroicon::OutlinedGlobeAlt)
                    ->visible(fn (CreatorDeliverable $record): bool => $campaign->status->isOpen() && in_array($record->status, [CreatorDeliverableStatus::Approved, CreatorDeliverableStatus::Missed], true) && Gate::allows('update', $record))
                    ->schema([
                        TextInput::make('published_url')->label('Public link')->url()->required()->maxLength(500),
                        DatePicker::make('published_on')->label('Published on')->required()->default(fn (): string => CarbonImmutable::today(TenantContext::timezone())->toDateString()),
                    ])
                    ->action(function (CreatorDeliverable $record, array $data): void {
                        DomainRules::attempt(fn () => app(CreatorCampaigns::class)->publish($record, $data['published_url'], $data['published_on'], $this->user()));
                        Notification::make()->title('"'.$record->title.'" published')->success()->send();
                    }),
                $this->figuresAction(verified: false),
                $this->figuresAction(verified: true),
                DeleteAction::make()->modalDescription('Removes content that was planned and never went further.'),
            ])
            ->emptyStateHeading('No content planned')
            ->emptyStateDescription('Plan what each creator delivers, then follow it to published.');
    }

    private function submitDraftAction(): Action
    {
        return Action::make('submitDraft')
            ->label('Upload draft')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->visible(fn (CreatorDeliverable $record): bool => $this->campaign()->status->isOpen()
                && in_array($record->status, [CreatorDeliverableStatus::Planned, CreatorDeliverableStatus::Submitted, CreatorDeliverableStatus::Approved], true)
                && Gate::allows('update', $record))
            ->modalDescription('The draft the creator sent for approval: the video, image, script or caption. It is checked for malware before anyone can open or approve it.')
            ->schema([
                CreatorFileUploads::field('file', CreatorFileKind::Draft, CreatorFiles::DraftTypes)->label('Draft')->required(),
                Textarea::make('note')->label('Creator\'s message')->maxLength(1000)->rows(3),
            ])
            ->action(function (CreatorDeliverable $record, array $data): void {
                $draft = DomainRules::attempt(fn (): CreatorFile => app(CreatorContentReviews::class)->submit($record, (string) $data['file'], (string) ($data['file_name'] ?? basename((string) $data['file'])), $data['note'] ?? null, $this->user()));
                Notification::make()->title("Draft {$draft->version} of \"{$record->title}\" uploaded")->body('Review it once its malware check passes.')->success()->send();
            });
    }

    private function reviewDraftAction(): Action
    {
        return Action::make('reviewDraft')
            ->label('Review draft')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->visible(fn (CreatorDeliverable $record): bool => $this->campaign()->status->isOpen()
                && $record->status === CreatorDeliverableStatus::Submitted
                && $record->latestDraft?->review_status === CreatorDraftReview::Pending
                && Gate::allows('update', $record))
            ->schema(fn (CreatorDeliverable $record): array => [
                Text::make(fn (): string => "Draft {$record->latestDraft?->version}: \"{$record->latestDraft?->file_name}\" · malware scan: {$record->latestDraft?->scanStatus()->getLabel()}"
                    .(filled($record->latestDraft?->note) ? " · creator's message: {$record->latestDraft->note}" : '')),
                Radio::make('decision')
                    ->options(['approve' => 'Approve the draft', 'changes' => 'Ask for changes'])
                    ->default('approve')
                    ->required()
                    ->live(),
                Textarea::make('review_note')
                    ->label(fn (Get $get): string => $get('decision') === 'changes' ? 'What to change' : 'Note for the creator')
                    ->required(fn (Get $get): bool => $get('decision') === 'changes')
                    ->maxLength(1000)
                    ->rows(3),
            ])
            ->action(function (CreatorDeliverable $record, array $data): void {
                $approve = ($data['decision'] ?? null) === 'approve';
                DomainRules::attempt(fn (): CreatorFile => app(CreatorContentReviews::class)->review($record->latestDraft, $approve, $data['review_note'] ?? null, $this->user()), $approve ? 'Not approved' : 'Not saved');
                Notification::make()->title($approve ? "\"{$record->title}\" approved" : "Changes asked for \"{$record->title}\"")->success()->send();
            });
    }

    private function draftHistoryAction(): Action
    {
        return Action::make('drafts')
            ->label('Drafts')
            ->icon(Heroicon::OutlinedRectangleStack)
            ->color('gray')
            ->visible(fn (CreatorDeliverable $record): bool => $record->latestDraft !== null && $record->latestDraft->version > 1)
            ->modalHeading(fn (CreatorDeliverable $record): string => "Drafts of \"{$record->title}\"")
            ->modalContent(fn (CreatorDeliverable $record) => view('filament.marketing.creator-draft-history', ['drafts' => $record->drafts()->with('reviewedBy')->orderByDesc('version')->get()]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    private function figuresAction(bool $verified): Action
    {
        return Action::make($verified ? 'verifyFigures' : 'reportedFigures')
            ->label($verified ? 'Verify figures' : 'Reported figures')
            ->icon($verified ? Heroicon::OutlinedShieldCheck : Heroicon::OutlinedChartBar)
            ->visible(fn (CreatorDeliverable $record): bool => $record->status === CreatorDeliverableStatus::Published && Gate::allows('update', $record))
            ->modalDescription($verified
                ? 'The figures as you checked them on the platform (insights shared by the creator on screen, or an export). These are used in the results.'
                : 'The figures as the creator reported them. Results use them until a member verifies the figures.')
            ->fillForm(fn (CreatorDeliverable $record): array => collect(CreatorDeliverable::Metrics)
                ->mapWithKeys(fn (string $metric): array => [$metric => $record->{($verified ? 'verified_' : 'reported_').$metric}])
                ->put('verification_note', $record->verification_note)
                ->all())
            ->schema([
                ...array_map(fn (string $metric): TextInput => TextInput::make($metric)->numeric()->integer()->minValue(0), CreatorDeliverable::Metrics),
                ...($verified ? [TextInput::make('verification_note')->label('How they were checked')->required()->maxLength(500)->columnSpanFull()] : []),
            ])
            ->modalWidth('lg')
            ->action(function (CreatorDeliverable $record, array $data) use ($verified): void {
                DomainRules::attempt(fn () => app(CreatorCampaigns::class)->recordMetrics($record, $data, $verified, $data['verification_note'] ?? null, $this->user()));
                Notification::make()->title($verified ? 'Figures verified' : 'Reported figures saved')->success()->send();
            });
    }

    /**
     * Where a figure comes from, and how far the creator's own number was
     * from the checked one.
     */
    private function source(CreatorDeliverable $deliverable, string $metric): ?string
    {
        if (! $deliverable->isVerified()) {
            return $deliverable->{'reported_'.$metric} === null ? null : 'reported';
        }

        $reported = $deliverable->{'reported_'.$metric};
        $verified = $deliverable->{'verified_'.$metric};

        if ($reported === null || $verified === null || $verified === 0 || $reported === $verified) {
            return 'verified';
        }

        return 'verified · reported '.($reported > $verified ? '+' : '').round(($reported - $verified) / $verified * 100).'%';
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
