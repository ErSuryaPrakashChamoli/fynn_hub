<?php

namespace App\Filament\Resources\ErrorGroups;

use App\Enums\ErrorStatus;
use App\Filament\Resources\ErrorGroups\Pages\ListErrorGroups;
use App\Filament\Resources\ErrorGroups\Pages\ViewErrorGroup;
use App\Models\ErrorGroup;
use App\Models\User;
use App\Services\Monitoring\ErrorTracker;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * The errors of FLI's own code, grouped and counted, for platform
 * administrators only (ErrorGroupPolicy): they can come from any
 * organization's work.
 */
class ErrorGroupResource extends Resource
{
    protected static ?string $model = ErrorGroup::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBugAnt;

    protected static string|UnitEnum|null $navigationGroup = 'Monitoring';

    protected static ?int $navigationSort = 9;

    protected static ?string $modelLabel = 'error';

    protected static ?string $slug = 'errors';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationBadge(): ?string
    {
        $open = ErrorGroup::query()->where('status', ErrorStatus::Open)->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->schema([
                    TextEntry::make('type')->label('Error')->weight('bold')->columnSpanFull(),
                    TextEntry::make('message')->placeholder('-')->helperText('Without quoted text, email addresses and long numbers. The whole message is in the log file.')->columnSpanFull(),
                    TextEntry::make('location')->label('In')->fontFamily('mono')->columnSpan(2),
                    TextEntry::make('happened_in')->label('Last during')->fontFamily('mono')->placeholder('-')->columnSpan(2),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('occurrences')->label('Times')->numeric(),
                    TextEntry::make('first_seen_at')->label('First seen')->dateTime(),
                    TextEntry::make('last_seen_at')->label('Last seen')->dateTime(),
                    TextEntry::make('lastOrganization.name')->label('Last organization')->placeholder('-'),
                    TextEntry::make('closedBy.name')->label('Closed by')->placeholder('-'),
                    TextEntry::make('closed_at')->label('Closed')->dateTime()->placeholder('-'),
                ])
                ->columns(4)
                ->columnSpanFull(),
            Section::make('How the code came there')
                ->description('The last time it happened, innermost first.')
                ->schema([
                    TextEntry::make('trace')->hiddenLabel()->fontFamily('mono')->listWithLineBreaks()->separator("\n")->placeholder('-'),
                ])
                ->collapsible()
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('type')->label('Error')->formatStateUsing(fn (ErrorGroup $record): string => $record->name())->description(fn (ErrorGroup $record): string => $record->location)->searchable(['type', 'location']),
                TextColumn::make('message')->wrap()->limit(160)->placeholder('-')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('occurrences')->label('Times')->numeric()->sortable(),
                TextColumn::make('first_seen_at')->label('First seen')->since()->sortable(),
                TextColumn::make('last_seen_at')->label('Last seen')->since()->sortable(),
            ])
            ->defaultSort('last_seen_at', 'desc')
            ->recordActions([ViewAction::make(), ...self::actions()]);
    }

    /**
     * @return list<Action>
     */
    public static function actions(): array
    {
        return [
            self::action('resolve', 'Error resolved', Heroicon::OutlinedCheckCircle, 'success', fn (ErrorGroup $record): bool => $record->status === ErrorStatus::Open)
                ->requiresConfirmation()
                ->modalDescription('If it happens again it opens again, and the platform is alerted.'),
            self::action('ignore', 'Error ignored', Heroicon::OutlinedEyeSlash, 'gray', fn (ErrorGroup $record): bool => $record->status === ErrorStatus::Open)
                ->requiresConfirmation()
                ->modalDescription('It is still counted, and nobody is alerted about it.'),
            self::action('reopen', 'Error opened again', Heroicon::OutlinedArrowPath, 'warning', fn (ErrorGroup $record): bool => $record->status !== ErrorStatus::Open),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListErrorGroups::route('/'),
            'view' => ViewErrorGroup::route('/{record}'),
        ];
    }

    /**
     * @param  'resolve'|'ignore'|'reopen'  $name  also the method of ErrorTracker
     */
    private static function action(string $name, string $done, Heroicon $icon, string $color, Closure $when): Action
    {
        return Action::make($name)
            ->icon($icon)
            ->color($color)
            ->visible(fn (ErrorGroup $record): bool => $when($record) && Gate::allows('update', $record))
            ->action(function (ErrorGroup $record, ErrorTracker $errors) use ($name, $done): void {
                abort_unless(Gate::allows('update', $record), 403);

                /** @var User $user */
                $user = Auth::user();
                $errors->{$name}($record, $user);

                Notification::make()->title($done)->success()->send();
            });
    }
}
