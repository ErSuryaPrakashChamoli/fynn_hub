<?php

namespace App\Filament\Resources\EmailSuppressions;

use App\Enums\Feature;
use App\Enums\SuppressionReason;
use App\Filament\Resources\EmailSuppressions\Pages\ListEmailSuppressions;
use App\Filament\Resources\Publications\PublicationResource;
use App\Filament\Support\DomainRules;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Services\Marketing\EmailSuppressions;
use App\Services\Platform\Entitlements;
use App\Support\BlindIndex;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Email addresses no campaign sends to: they bounced, marked an email as
 * spam, or a member added them. Found by the full address; shown masked.
 */
class EmailSuppressionResource extends Resource
{
    protected static ?string $model = EmailSuppression::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNoSymbol;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Email suppressions';

    protected static ?string $modelLabel = 'email suppression';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::MarketingAutomation) && parent::canAccess();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('liftedBy'))
            ->defaultSort('suppressed_at', 'desc')
            ->columns([
                TextColumn::make('masked_email')->label('Address')->placeholder('Erased on request')
                    ->description(fn (EmailSuppression $record): string => Str::limit(self::origin($record), 120)),
                TextColumn::make('reason')->badge()
                    ->color(fn (SuppressionReason $state): string => $state === SuppressionReason::Manual ? 'gray' : 'danger')
                    ->description(fn (EmailSuppression $record): string => $record->reason->blocksServiceMessages() ? 'No emails at all' : 'No marketing; enquiry emails still go'),
                TextColumn::make('suppressed_at')->label('Since')->dateTime('d M Y, H:i', PublicationResource::timezone())->sortable(),
                TextColumn::make('lifted_at')->label('Emailed again')->dateTime('d M Y', PublicationResource::timezone())->placeholder('—')
                    ->description(fn (EmailSuppression $record): ?string => $record->lifted_at === null ? null : Str::limit(trim(($record->liftedBy?->name ?? 'A former member').': '.$record->lift_note), 120)),
            ])
            ->filters([
                TernaryFilter::make('active')
                    ->label('Suppressed now')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('lifted_at'),
                        false: fn (Builder $query): Builder => $query->whereNotNull('lifted_at'),
                    ),
                SelectFilter::make('reason')->options(SuppressionReason::class),
                Filter::make('address')
                    ->schema([TextInput::make('email')->label('Full email address')->email()])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['email'] ?? null) ? $query->where('email_hash', app(BlindIndex::class)->email((string) $data['email'])) : $query)
                    ->indicateUsing(fn (array $data): ?string => filled($data['email'] ?? null) ? 'Address: '.$data['email'] : null),
            ])
            ->recordActions([
                Action::make('lift')
                    ->label('Email again')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->authorize('lift')
                    ->modalDescription(fn (EmailSuppression $record): string => $record->reason === SuppressionReason::Complaint
                        ? 'This person marked one of your emails as spam. Email them again only if they asked to get your emails.'
                        : 'Campaigns will email this address again. If it bounces again it is suppressed again.')
                    ->schema([
                        Textarea::make('note')->label('Why')->required()->maxLength(500)->rows(3)
                            ->placeholder('For example: asked on the phone on 14 Dec to get offers again; mailbox fixed.'),
                    ])
                    ->action(function (EmailSuppression $record, array $data): void {
                        DomainRules::attempt(fn () => app(EmailSuppressions::class)->lift($record, (string) $data['note'], self::user()));
                        Notification::make()->title('The address will be emailed again')->success()->send();
                    }),
            ]);
    }

    /**
     * Where the suppression came from, and what the mail server said.
     */
    public static function origin(EmailSuppression $record): string
    {
        $source = match ($record->source) {
            EmailSuppressions::SourceManual => 'Added by hand',
            EmailSuppressions::SourceImport => 'From a bounce file',
            default => 'Reported by '.Str::headline($record->source),
        };

        return filled($record->detail) ? "{$source}: {$record->detail}" : $source;
    }

    public static function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmailSuppressions::route('/'),
        ];
    }
}
