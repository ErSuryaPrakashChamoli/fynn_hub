<?php

namespace App\Filament\Resources\Campaigns\RelationManagers;

use App\Enums\EmailFeedbackType;
use App\Enums\MarketingMessageStatus;
use App\Enums\SkipReason;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Publications\PublicationResource;
use App\Models\MarketingMessage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Who the campaign reached, who followed a link, which emails bounced or
 * were marked as spam, and why the others were skipped.
 */
class MessagesRelationManager extends RelationManager
{
    protected static string $relationship = 'messages';

    protected static ?string $title = 'Messages';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('lead'))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('lead.reference')->label('Enquiry')->placeholder('—')
                    ->description(fn (MarketingMessage $record): ?string => Gate::allows('view', $record->lead) ? $record->lead?->customer_name : null)
                    ->url(fn (MarketingMessage $record): ?string => $record->lead !== null && Gate::allows('view', $record->lead) ? LeadResource::getUrl('view', ['record' => $record->lead]) : null),
                TextColumn::make('status')->badge(),
                TextColumn::make('skip_reason')->label('Why skipped')->placeholder('—'),
                TextColumn::make('sent_at')->label('Sent')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—'),
                TextColumn::make('feedback')->label('Mail server reported')->badge()->placeholder('—')
                    ->description(fn (MarketingMessage $record): ?string => $record->feedback_at?->setTimezone(PublicationResource::timezone())->format('d M Y, H:i')),
                TextColumn::make('first_clicked_at')->label('First click')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—'),
                TextColumn::make('error')->placeholder('—')->limit(60)->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(MarketingMessageStatus::class),
                SelectFilter::make('skip_reason')->label('Why skipped')->options(SkipReason::class),
                SelectFilter::make('feedback')->label('Mail server reported')->options(EmailFeedbackType::class),
            ]);
    }
}
