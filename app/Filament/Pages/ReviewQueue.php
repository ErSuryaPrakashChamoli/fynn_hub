<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Enums\ReviewReason;
use App\Enums\ReviewStatus;
use App\Filament\Resources\Leads\Actions\LeadReviewActions;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use App\Services\Distribution\EligibilityPolicy;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Leads waiting for a person: held back by their source or a low quality
 * score, or stopped by missing details or a refused consent. Oldest first.
 */
class ReviewQueue extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.review-queue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Leads';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Review queue';

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ReviewLeads->value);
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = self::waiting()->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public function table(Table $table): Table
    {
        $refresh = fn (): mixed => $this->resetTable();

        return $table
            ->query(self::waiting()->with(['source', 'contact']))
            ->defaultSort('received_at')
            ->columns([
                TextColumn::make('reference')
                    ->weight('medium')
                    ->url(fn (Lead $record): string => LeadResource::getUrl('view', ['record' => $record])),
                TextColumn::make('received_at')->label('Received')->since()->sortable(),
                TextColumn::make('customer_name')->label('Customer')->placeholder('-')->limit(30),
                TextColumn::make('masked_mobile')
                    ->label('Mobile')
                    ->state(fn (Lead $record): ?string => $record->contact?->maskedMobile())
                    ->placeholder('Missing'),
                TextColumn::make('source.name')->label('Source'),
                TextColumn::make('review_reason')->label('Why')->badge()->color('warning'),
                TextColumn::make('distribution_reason')
                    ->label('Detail')
                    ->formatStateUsing(fn (?string $state): ?string => EligibilityPolicy::reasonLabel($state))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('quality_score')
                    ->label('Quality')
                    ->badge()
                    ->color(fn (?int $state): string => match (true) {
                        $state === null => 'gray',
                        $state >= 70 => 'success',
                        $state >= 40 => 'warning',
                        default => 'danger',
                    })
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('review_reason')->label('Why')->options(ReviewReason::class)->multiple(),
                SelectFilter::make('lead_source_id')->label('Source')->relationship('source', 'name'),
            ])
            ->recordActions([
                LeadReviewActions::approve($refresh),
                LeadReviewActions::reject($refresh),
                LeadReviewActions::correct($refresh),
                Action::make('open')
                    ->label('Open')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->color('gray')
                    ->url(fn (Lead $record): string => LeadResource::getUrl('view', ['record' => $record])),
            ])
            ->toolbarActions([
                LeadReviewActions::bulkApprove(),
                LeadReviewActions::bulkReject(),
            ])
            ->emptyStateHeading('Nothing to review')
            ->emptyStateDescription('Leads held back by a source, a low quality score, missing details or a refused consent appear here.');
    }

    /**
     * @return Builder<Lead>
     */
    public static function waiting(): Builder
    {
        return Lead::query()->where('review_status', ReviewStatus::Pending);
    }
}
