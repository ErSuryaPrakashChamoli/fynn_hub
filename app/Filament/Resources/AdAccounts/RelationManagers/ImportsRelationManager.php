<?php

namespace App\Filament\Resources\AdAccounts\RelationManagers;

use App\Filament\Resources\AdSpendImports\AdSpendImportResource;
use App\Models\AdSpendImport;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

/**
 * The spend files imported into this account.
 */
class ImportsRelationManager extends RelationManager
{
    protected static string $relationship = 'imports';

    protected static ?string $title = 'Spend imports';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (AdSpendImport $record): string => AdSpendImportResource::getUrl('view', ['record' => $record]))
            ->columns(AdSpendImportResource::columns(withAccount: false));
    }
}
