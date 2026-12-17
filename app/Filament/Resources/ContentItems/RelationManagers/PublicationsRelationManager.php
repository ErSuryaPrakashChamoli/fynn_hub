<?php

namespace App\Filament\Resources\ContentItems\RelationManagers;

use App\Enums\Feature;
use App\Filament\Resources\Publications\Actions\PublicationActions;
use App\Filament\Resources\Publications\PublicationResource;
use App\Services\Platform\Entitlements;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Where this content is posted, and how each post went.
 */
class PublicationsRelationManager extends RelationManager
{
    protected static string $relationship = 'publications';

    protected static ?string $title = 'Posts';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return app(Entitlements::class)->allows(Feature::SocialPublishing) && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['socialAccount', 'latestInsight']))
            ->defaultSort('scheduled_for', 'desc')
            ->columns(PublicationResource::columns(withContent: false))
            ->recordActions([
                ActionGroup::make(PublicationActions::all()),
            ]);
    }
}
