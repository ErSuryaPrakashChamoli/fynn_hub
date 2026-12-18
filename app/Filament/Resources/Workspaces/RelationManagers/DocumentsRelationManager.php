<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Enums\AssetScanStatus;
use App\Enums\ClientDocumentStatus;
use App\Enums\ClientDocumentType;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\DomainRules;
use App\Models\ClientDocument;
use App\Models\Prospect;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientDocumentStore;
use App\Services\Finance\BillingProfile;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Documents of a client or a prospect: proposals, quotations, contracts,
 * agreements, briefs, guidelines. Files stay on a private disk; every
 * download is authorized and audited. Client documents can be shared with
 * the client's portal users.
 */
class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    protected static ?string $title = 'Documents';

    /**
     * MIME types accepted for client documents: PDF, Office files, images
     * and plain text.
     *
     * @var list<string>
     */
    public const array AcceptedFileTypes = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'image/png',
        'image/jpeg',
        'text/plain',
        'text/csv',
    ];

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        $forClient = $this->getOwnerRecord() instanceof Workspace;

        return $schema
            ->components([
                FileUpload::make('path')
                    ->label('File')
                    ->disk(fn (): string => (string) config('fynnhub.clients.documents_disk'))
                    ->directory(fn (): string => config('fynnhub.clients.documents_directory').'/'.TenantContext::id())
                    ->visibility('private')
                    ->acceptedFileTypes(self::AcceptedFileTypes)
                    ->maxSize(fn (): int => (int) config('fynnhub.clients.max_document_kilobytes'))
                    ->storeFileNamesIn('file_name')
                    ->preventFilePathTampering()
                    ->required()
                    ->visibleOn('create')
                    ->columnSpanFull(),
                Select::make('type')->options(ClientDocumentType::class)->default(ClientDocumentType::Proposal)->required()->live(),
                TextInput::make('title')->required()->maxLength(200),
                Select::make('status')->options(ClientDocumentStatus::class)->default(ClientDocumentStatus::Draft)->required(),
                Select::make('brand_id')
                    ->label('Brand')
                    ->relationship('brand', 'name', fn (Builder $query) => $query->where('workspace_id', $this->getOwnerRecord()->getKey()))
                    ->visible($forClient),
                DatePicker::make('effective_on')->label('Starts on'),
                DatePicker::make('expires_on')
                    ->label('Expires on')
                    ->afterOrEqual('effective_on')
                    ->helperText(fn (Get $get): ?string => self::hasTerm($get('type')) ? 'Signed documents raise a renewal alert before this date.' : null),
                TextInput::make('renewal_notice_days')
                    ->label('Renewal notice (days)')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(365)
                    ->placeholder((string) config('fynnhub.clients.renewal_notice_days')),
                TextInput::make('value')->numeric()->minValue(0)->maxValue(999_999_999_999),
                Select::make('currency')->options(InvoiceResource::Currencies)->default(fn (): string => BillingProfile::currentCurrency())->required()->selectablePlaceholder(false),
                Toggle::make('shared_with_client')
                    ->label('Visible to the client in the portal')
                    ->visible($forClient),
                Textarea::make('notes')->rows(2)->maxLength(1000)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['brand', 'uploadedBy']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('title')->searchable()->description(fn (ClientDocument $record): string => $record->file_name),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('status')->badge(),
                TextColumn::make('brand.name')->label('Brand')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('expires_on')
                    ->label('Expires')
                    ->date('d M Y')
                    ->placeholder('—')
                    ->sortable()
                    ->color(fn (ClientDocument $record): ?string => self::expiryColor($record)),
                TextColumn::make('value')->money(fn (ClientDocument $record): string => $record->currency)->placeholder('—')->toggleable(),
                TextColumn::make('scan_status')
                    ->label('Malware scan')
                    ->badge()
                    ->tooltip(fn (ClientDocument $record): ?string => $record->scan_detail)
                    ->toggleable(),
                IconColumn::make('shared_with_client')->label('Client can see')->boolean()->visible($this->getOwnerRecord() instanceof Workspace),
                TextColumn::make('size')->formatStateUsing(fn (int $state): string => Number::fileSize($state))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('uploadedBy.name')->label('Uploaded by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Uploaded')->date('d M Y')->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')->options(ClientDocumentType::class)->multiple(),
                SelectFilter::make('status')->options(ClientDocumentStatus::class)->multiple(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Upload document')
                    ->using(fn (array $data): ClientDocument => DomainRules::attempt(fn (): ClientDocument => $this->store($data))),
            ])
            ->recordActions([
                self::downloadAction(),
                EditAction::make()
                    ->using(fn (ClientDocument $record, array $data): ClientDocument => app(ClientDocumentStore::class)->update($record, Arr::except($data, ['path', 'file_name']))),
                Action::make('delete')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The file is deleted permanently.')
                    ->authorize('delete')
                    ->action(function (ClientDocument $record): void {
                        app(ClientDocumentStore::class)->delete($record);
                        Notification::make()->title('Document deleted')->success()->send();
                    }),
            ]);
    }

    /**
     * Download through the panel: authorized per document, audited, and
     * only once the file has passed its malware scan. An infected file was
     * deleted, so there is nothing to download.
     */
    public static function downloadAction(): Action
    {
        return Action::make('download')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->authorize('view')
            ->visible(fn (ClientDocument $record): bool => $record->scanStatus() !== AssetScanStatus::Infected)
            ->action(function (ClientDocument $record): StreamedResponse {
                $user = Auth::user();
                assert($user instanceof User);

                return DomainRules::attempt(fn (): StreamedResponse => app(ClientDocumentStore::class)->download($record, $user), 'Not available');
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function store(array $data): ClientDocument
    {
        $owner = $this->getOwnerRecord();
        $user = Auth::user();
        assert($user instanceof User);

        $attributes = Arr::except($data, ['path', 'file_name']);
        $attributes[$owner instanceof Prospect ? 'prospect_id' : 'workspace_id'] = $owner->getKey();

        return app(ClientDocumentStore::class)->record($attributes, (string) $data['path'], (string) ($data['file_name'] ?? basename((string) $data['path'])), $user);
    }

    private static function hasTerm(mixed $type): bool
    {
        $type = $type instanceof ClientDocumentType ? $type : ClientDocumentType::tryFrom((string) $type);

        return $type?->hasTerm() === true;
    }

    private static function expiryColor(ClientDocument $record): ?string
    {
        if ($record->expires_on === null || $record->status !== ClientDocumentStatus::Signed) {
            return null;
        }

        if ($record->expires_on->isPast()) {
            return 'danger';
        }

        return $record->expires_on->lte(today()->addDays($record->noticeDays())) ? 'warning' : null;
    }
}
