<?php

namespace App\Filament\Resources\Workspaces;

use App\Filament\Resources\Workspaces\Pages\ManageWorkspaces;
use App\Models\Workspace;
use App\Rules\SafeOutboundUrl;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * An agency's clients, or a business's brands. Archived, never deleted:
 * leads keep their workspace.
 */
class WorkspaceResource extends Resource
{
    protected static ?string $model = Workspace::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 0;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return Str::lower(TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'workspace');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('industry')->maxLength(100),
                TextInput::make('website_url')->label('Website')->url()->maxLength(255)->rule(new SafeOutboundUrl),
                Textarea::make('notes')->rows(3)->maxLength(2000)->columnSpanFull(),
            ])
            ->columns(3);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn ($query) => $query->withCount('leads'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('slug')->color('gray'),
                TextColumn::make('industry')->placeholder('—')->toggleable(),
                IconColumn::make('is_default')->label('Default')->boolean(),
                TextColumn::make('status')->badge()->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('leads_count')->label('Leads')->numeric()->sortable(),
                TextColumn::make('created_at')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(['active' => 'Active', 'archived' => 'Archived'])->default('active'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('archive')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Archived workspaces keep their leads and reports but receive no new members or sources.')
                    ->visible(fn (Workspace $record): bool => $record->isActive() && ! $record->is_default)
                    ->authorize('update')
                    ->action(function (Workspace $record): void {
                        $record->update(['status' => 'archived']);
                        Notification::make()->title('Archived')->success()->send();
                    }),
                Action::make('restore')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (Workspace $record): bool => ! $record->isActive())
                    ->authorize('update')
                    ->action(function (Workspace $record): void {
                        $record->update(['status' => 'active']);
                        Notification::make()->title('Restored')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageWorkspaces::route('/'),
        ];
    }
}
