<?php

namespace App\Filament\Resources\ReportSchedules;

use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportType;
use App\Filament\Resources\Publications\PublicationResource;
use App\Filament\Resources\ReportSchedules\Pages\CreateReportSchedule;
use App\Filament\Resources\ReportSchedules\Pages\EditReportSchedule;
use App\Filament\Resources\ReportSchedules\Pages\ListReportSchedules;
use App\Models\CustomReport;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\Reports\ReportScheduler;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Reports emailed to chosen team members every day, week or month, as
 * Excel or CSV. Each recipient receives what they could see on the Reports
 * page; the lead list (customers' details) is never scheduled. A custom
 * report is sent with its own filters.
 */
class ReportScheduleResource extends Resource
{
    protected static ?string $model = ReportSchedule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 98;

    protected static ?string $navigationLabel = 'Scheduled reports';

    protected static ?string $modelLabel = 'scheduled report';

    /**
     * The weekdays, ISO numbered (Monday is 1).
     *
     * @var array<int, string>
     */
    public const array Weekdays = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextInput::make('name')->required()->maxLength(150),
                        Select::make('report')
                            ->options(collect(ReportType::schedulableCases())->mapWithKeys(fn (ReportType $type): array => [$type->value => $type->getLabel()])->all())
                            ->default(ReportType::BySource->value)
                            ->required()
                            ->live()
                            ->helperText('The lead list carries customers\' details and is only downloaded by hand.'),
                        Select::make('custom_report_id')
                            ->label('Custom report')
                            ->options(fn (): array => CustomReport::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->in(fn (): array => CustomReport::query()->pluck('id')->all())
                            ->required(fn (Get $get): bool => self::report($get('report')) === ReportType::Custom)
                            ->visible(fn (Get $get): bool => self::report($get('report')) === ReportType::Custom)
                            ->helperText('Sent with the custom report\'s own filters.'),
                        Radio::make('format')->options(ReportFormat::class)->default(ReportFormat::Excel)->required()->inline(),
                        Toggle::make('is_active')->label('Send it')->default(true),
                    ])
                    ->columns(2),
                Section::make('When')
                    ->schema([
                        Radio::make('frequency')->options(ReportFrequency::class)->default(ReportFrequency::Weekly)->required()->live(),
                        Select::make('weekday')
                            ->label('On')
                            ->options(self::Weekdays)
                            ->default(1)
                            ->required(fn (Get $get): bool => self::frequency($get('frequency')) === ReportFrequency::Weekly)
                            ->visible(fn (Get $get): bool => self::frequency($get('frequency')) === ReportFrequency::Weekly),
                        Select::make('send_hour')
                            ->label('At')
                            ->options(collect(range(0, 23))->mapWithKeys(fn (int $hour): array => [$hour => sprintf('%02d:00', $hour)])->all())
                            ->default(8)
                            ->required()
                            ->helperText(fn (): string => 'In the organisation\'s timezone ('.PublicationResource::timezone().').'),
                    ])
                    ->columns(3),
                Section::make('Which leads')
                    ->visible(fn (Get $get): bool => self::report($get('report')) !== ReportType::Custom)
                    ->schema([
                        Select::make('lead_source_id')
                            ->label('Source')
                            ->placeholder('All sources')
                            ->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->in(fn (): array => LeadSource::query()->pluck('id')->all()),
                        Select::make('loan_product_id')
                            ->label('Loan product')
                            ->placeholder('All products')
                            ->options(fn (): array => LoanProduct::query()->orderBy('sort_order')->pluck('name', 'id')->all())
                            ->in(fn (): array => LoanProduct::query()->pluck('id')->all()),
                    ])
                    ->columns(2),
                Section::make('To')
                    ->schema([
                        CheckboxList::make('recipient_user_ids')
                            ->hiddenLabel()
                            ->options(fn (): array => ReportScheduler::eligibleRecipients()->mapWithKeys(fn (User $user): array => [$user->getKey() => $user->name.' ('.$user->email.')'])->all())
                            ->in(fn (): array => ReportScheduler::eligibleRecipients()->modelKeys())
                            ->required()
                            ->columns(2)
                            ->helperText('Members who can see reports. A member limited to some clients receives only those clients\' figures.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('customReport'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()
                    ->description(fn (ReportSchedule $record): string => ($record->report === ReportType::Custom ? 'Custom report "'.$record->customReport?->name.'"' : $record->report->getLabel()).', '.$record->format->getLabel()),
                TextColumn::make('frequency')->label('When')
                    ->formatStateUsing(fn (ReportSchedule $record): string => self::describeTiming($record)),
                TextColumn::make('recipient_user_ids')->label('To')
                    ->formatStateUsing(fn (ReportSchedule $record): string => count($record->recipient_user_ids).' member(s)'),
                TextColumn::make('next_run_at')->label('Next')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—'),
                TextColumn::make('last_sent_at')->label('Last sent')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('Not yet')
                    ->description(fn (ReportSchedule $record): ?string => $record->last_error),
                ToggleColumn::make('is_active')->label('On')
                    ->afterStateUpdated(fn (ReportSchedule $record) => self::reschedule($record)),
            ])
            ->recordActions([
                Action::make('sendToMe')
                    ->label('Send me the latest')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Emails you the report for its most recent period, as you can see it. Others are not sent anything.')
                    ->authorize('update')
                    ->action(function (ReportSchedule $record): void {
                        /** @var User $user */
                        $user = Filament::auth()->user();
                        $sent = app(ReportScheduler::class)->send($record, CarbonImmutable::now(), only: $user);

                        $sent === 1
                            ? Notification::make()->title('Report sent to '.$user->email)->success()->send()
                            : Notification::make()->title('Not sent')->body('You cannot see reports, or the email could not be sent.')->danger()->send();
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function describeTiming(ReportSchedule $schedule): string
    {
        $hour = sprintf('%02d:00', $schedule->send_hour);

        return match ($schedule->frequency) {
            ReportFrequency::Daily => "Every day at {$hour}",
            ReportFrequency::Weekly => 'Every '.(self::Weekdays[$schedule->weekday ?? 1] ?? 'Monday')." at {$hour}",
            ReportFrequency::Monthly => "On the 1st at {$hour}",
        };
    }

    /**
     * Set the next sending time from now (none while switched off).
     */
    public static function reschedule(ReportSchedule $schedule): void
    {
        $schedule->forceFill([
            'next_run_at' => $schedule->is_active ? app(ReportScheduler::class)->nextRun($schedule, CarbonImmutable::now()) : null,
        ])->save();
    }

    /**
     * The form's answers as stored: a weekday only for a weekly report, a
     * custom report only for that type and source and product only for
     * the others, recipients as member IDs.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalise(array $data): array
    {
        $frequency = self::frequency($data['frequency'] ?? null);
        $custom = self::report($data['report'] ?? null) === ReportType::Custom;

        return [
            'name' => $data['name'],
            'report' => $data['report'],
            'custom_report_id' => $custom && filled($data['custom_report_id'] ?? null) ? (int) $data['custom_report_id'] : null,
            'format' => $data['format'],
            'frequency' => $frequency,
            'weekday' => $frequency === ReportFrequency::Weekly ? (int) ($data['weekday'] ?? 1) : null,
            'send_hour' => (int) $data['send_hour'],
            'lead_source_id' => ! $custom && filled($data['lead_source_id'] ?? null) ? (int) $data['lead_source_id'] : null,
            'loan_product_id' => ! $custom && filled($data['loan_product_id'] ?? null) ? (int) $data['loan_product_id'] : null,
            'recipient_user_ids' => array_values(array_map(intval(...), (array) ($data['recipient_user_ids'] ?? []))),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }

    public static function frequency(mixed $value): ?ReportFrequency
    {
        return $value instanceof ReportFrequency ? $value : ReportFrequency::tryFrom((string) $value);
    }

    public static function report(mixed $value): ?ReportType
    {
        return $value instanceof ReportType ? $value : ReportType::tryFrom((string) $value);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReportSchedules::route('/'),
            'create' => CreateReportSchedule::route('/create'),
            'edit' => EditReportSchedule::route('/{record}/edit'),
        ];
    }
}
