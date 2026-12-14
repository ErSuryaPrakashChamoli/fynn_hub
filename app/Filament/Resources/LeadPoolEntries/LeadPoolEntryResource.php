<?php

namespace App\Filament\Resources\LeadPoolEntries;

use App\Enums\PoolEntryStatus;
use App\Filament\Resources\LeadPoolEntries\Pages\ManageLeadPoolEntries;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\LeadPoolEntry;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Leads published to the open and odd-hour pools, and who claimed them.
 */
class LeadPoolEntryResource extends Resource
{
    protected static ?string $model = LeadPoolEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxStack;

    protected static string|UnitEnum|null $navigationGroup = 'Leads';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Lead pool';

    protected static ?string $modelLabel = 'pool entry';

    protected static ?string $pluralModelLabel = 'pool entries';

    public static function getNavigationBadge(): ?string
    {
        $open = LeadPoolEntry::query()->where('status', PoolEntryStatus::Open)->where('expires_at', '>', now())->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('lead'))
            ->defaultSort('opened_at', 'desc')
            ->columns([
                TextColumn::make('lead.reference')
                    ->label('Lead')
                    ->searchable()
                    ->url(fn (LeadPoolEntry $record): ?string => $record->lead === null ? null : LeadResource::getUrl('view', ['record' => $record->lead])),
                TextColumn::make('pool')->formatStateUsing(fn (string $state): string => $state === 'odd_hour' ? 'Odd-hour' : 'Open'),
                TextColumn::make('status')->badge(),
                TextColumn::make('opened_at')->label('Opened')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('expires_at')->label('Claim by')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('claimed_by_lms_employee_id')->label('Claimed by')->placeholder('-'),
                TextColumn::make('claimed_at')->label('Claimed')->since()->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('status')->options(PoolEntryStatus::class)->multiple(),
                SelectFilter::make('pool')->options(['open' => 'Open', 'odd_hour' => 'Odd-hour']),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLeadPoolEntries::route('/'),
        ];
    }
}
