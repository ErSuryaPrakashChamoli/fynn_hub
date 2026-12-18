<?php

namespace App\Filament\Resources\OutcomeImports;

use App\Enums\ImportStatus;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Resources\OutcomeImports\Pages\CreateOutcomeImport;
use App\Filament\Resources\OutcomeImports\Pages\ListOutcomeImports;
use App\Filament\Resources\OutcomeImports\Pages\ViewOutcomeImport;
use App\Models\OutcomeImport;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Sales progress for many leads at once, from a spreadsheet, for leads no
 * LMS holds: the same step reached and outcome as Record progress on a
 * lead, recorded as the member who uploads the file.
 */
class OutcomeImportResource extends Resource
{
    protected static ?string $model = OutcomeImport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Leads';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Outcome imports';

    protected static ?string $modelLabel = 'outcome import';

    protected static ?string $recordTitleAttribute = 'file_name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                FileUpload::make('file_path')
                    ->label('Sales progress')
                    ->helperText('CSV or Excel (.xlsx), one row per lead: its FLI reference (or the customer\'s mobile number or email), the step reached and/or the outcome, and optionally the approved or disbursed amount, the date and a note. The first row must hold the column headers. At most '.number_format((int) config('fynnhub.imports.max_rows')).' rows.')
                    ->disk(fn (): string => (string) config('fynnhub.imports.disk'))
                    ->directory(fn (): string => 'outcome-imports/'.TenantContext::id())
                    ->visibility('private')
                    ->acceptedFileTypes(LeadImportResource::AcceptedFileTypes)
                    ->mimeTypeMap(['csv' => 'text/csv', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(fn (): int => (int) config('fynnhub.imports.max_file_kilobytes'))
                    ->storeFileNamesIn('file_name')
                    ->preventFilePathTampering()
                    ->required()
                    ->columnSpanFull(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('file_name')->label('File'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('user.name')->label('Uploaded by')->placeholder('—'),
                        TextEntry::make('created_at')->label('Uploaded')->dateTime('d M Y, H:i'),
                        TextEntry::make('total_rows')->label('Rows'),
                        TextEntry::make('recorded_rows')->label('Recorded'),
                        TextEntry::make('unchanged_rows')->label('Already recorded'),
                        TextEntry::make('failed_rows')->label('Not recorded')->color(fn (OutcomeImport $record): ?string => $record->failed_rows > 0 ? 'danger' : null),
                        TextEntry::make('error')->color('danger')->placeholder('—')->columnSpanFull()->visible(fn (OutcomeImport $record): bool => filled($record->error)),
                    ])
                    ->columns(4),
                Section::make('Rows not recorded')
                    ->visible(fn (OutcomeImport $record): bool => filled($record->errors))
                    ->description(fn (OutcomeImport $record): ?string => $record->failed_rows > count((array) $record->errors) ? 'The first '.count((array) $record->errors).' are listed.' : null)
                    ->schema([
                        RepeatableEntry::make('errors')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('row')->label('Row'),
                                TextEntry::make('message')->label('Problem')->columnSpan(3),
                            ])
                            ->columns(4),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->defaultSort('created_at', 'desc')
            ->poll('10s')
            ->columns([
                TextColumn::make('created_at')->label('Uploaded')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('file_name')->label('File')->wrap()->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('total_rows')->label('Rows')->numeric(),
                TextColumn::make('recorded_rows')->label('Recorded')->numeric(),
                TextColumn::make('unchanged_rows')->label('Already recorded')->numeric()->toggleable(),
                TextColumn::make('failed_rows')->label('Not recorded')->numeric()->color(fn (OutcomeImport $record): ?string => $record->failed_rows > 0 ? 'danger' : null),
                TextColumn::make('user.name')->label('Uploaded by')->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(ImportStatus::class),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOutcomeImports::route('/'),
            'create' => CreateOutcomeImport::route('/create'),
            'view' => ViewOutcomeImport::route('/{record}'),
        ];
    }
}
