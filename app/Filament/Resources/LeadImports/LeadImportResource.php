<?php

namespace App\Filament\Resources\LeadImports;

use App\Enums\ImportStatus;
use App\Enums\SourceDriver;
use App\Filament\Resources\LeadImports\Pages\CreateLeadImport;
use App\Filament\Resources\LeadImports\Pages\ListLeadImports;
use App\Filament\Resources\LeadImports\Pages\ViewLeadImport;
use App\Filament\Resources\LeadImports\RelationManagers\RowsRelationManager;
use App\Filament\Resources\LeadImports\Schemas\LeadImportInfolist;
use App\Models\LeadImport;
use App\Models\LeadSource;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Spreadsheet imports: upload a CSV or Excel file, map its columns, and
 * every row goes through the same intake pipeline as API leads.
 */
class LeadImportResource extends Resource
{
    protected static ?string $model = LeadImport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Leads';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Imports';

    protected static ?string $modelLabel = 'lead import';

    protected static ?string $recordTitleAttribute = 'file_name';

    /**
     * MIME types browsers and servers report for CSV and Excel files.
     *
     * @var list<string>
     */
    public const array AcceptedFileTypes = [
        'text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'text/x-csv',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                FileUpload::make('file_path')
                    ->label('Spreadsheet')
                    ->helperText('CSV or Excel (.xlsx). The first row must hold the column headers. At most '.number_format((int) config('fynnhub.imports.max_rows')).' rows.')
                    ->disk(fn (): string => (string) config('fynnhub.imports.disk'))
                    ->directory(fn (): string => config('fynnhub.imports.directory').'/'.TenantContext::id())
                    ->visibility('private')
                    ->acceptedFileTypes(self::AcceptedFileTypes)
                    ->mimeTypeMap(['csv' => 'text/csv', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(fn (): int => (int) config('fynnhub.imports.max_file_kilobytes'))
                    ->storeFileNamesIn('file_name')
                    ->preventFilePathTampering()
                    ->required()
                    ->columnSpanFull(),
                Select::make('lead_source_id')
                    ->label('Lead source')
                    ->options(fn (): array => self::importSources())
                    ->default(fn (): ?int => LeadSource::findByCode(LeadSource::ManualImport)?->getKey())
                    ->helperText('Sources whose integration is "CSV import". The source decides whether leads go to the LMS or wait for review.')
                    ->required(),
                Select::make('workspace_id')
                    ->label('Workspace')
                    ->options(fn (): array => Workspace::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->placeholder('The source\'s workspace, or the default one')
                    ->visible(fn (): bool => Workspace::query()->count() > 1),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return LeadImportInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['source', 'user']))
            ->defaultSort('created_at', 'desc')
            ->poll('10s')
            ->columns([
                TextColumn::make('file_name')->label('File')->searchable()->limit(40),
                TextColumn::make('source.name')->label('Source'),
                TextColumn::make('status')->badge(),
                TextColumn::make('total_rows')->label('Rows')->numeric(),
                TextColumn::make('created_rows')->label('New leads')->numeric(),
                TextColumn::make('repeat_rows')->label('Existing leads')->numeric()->toggleable(),
                TextColumn::make('failed_rows')->label('Failed')->numeric()->color(fn (int $state): ?string => $state > 0 ? 'danger' : null),
                TextColumn::make('user.name')->label('Uploaded by')->placeholder('-')->toggleable(),
                TextColumn::make('created_at')->label('Uploaded')->dateTime('d M Y, H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(ImportStatus::class)->multiple(),
                SelectFilter::make('lead_source_id')->label('Source')->relationship('source', 'name'),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * @return array<int, string>
     */
    public static function importSources(): array
    {
        return LeadSource::query()
            ->where('driver', SourceDriver::CsvImport)
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public static function getRelations(): array
    {
        return [
            RowsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeadImports::route('/'),
            'create' => CreateLeadImport::route('/create'),
            'view' => ViewLeadImport::route('/{record}'),
        ];
    }
}
