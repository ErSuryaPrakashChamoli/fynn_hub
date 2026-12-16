<?php

namespace App\Filament\Resources\Creators\RelationManagers;

use App\Filament\Resources\CreatorCampaigns\CreatorCampaignResource;
use App\Models\CreatorCollaboration;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The campaigns a creator has been part of, with what was agreed. A member
 * limited to some clients sees those clients' campaigns only.
 */
class CampaignsRelationManager extends RelationManager
{
    protected static string $relationship = 'collaborations';

    protected static ?string $title = 'Campaigns';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['campaign', 'workspace']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('campaign.name')->label('Campaign'),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('status')->badge(),
                TextColumn::make('fee')->money(fn (CreatorCollaboration $record): string => $record->campaign->currency, locale: 'en_IN')->placeholder('—'),
                TextColumn::make('signed_on')->label('Signed')->date('d M Y')->placeholder('—'),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Open campaign')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(fn (CreatorCollaboration $record): string => CreatorCampaignResource::getUrl('view', ['record' => $record->creator_campaign_id])),
            ])
            ->emptyStateHeading('Not in any campaign yet');
    }
}
