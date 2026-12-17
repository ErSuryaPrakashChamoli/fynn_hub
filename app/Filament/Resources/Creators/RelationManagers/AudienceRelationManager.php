<?php

namespace App\Filament\Resources\Creators\RelationManagers;

use App\Enums\CreatorAudienceSource;
use App\Enums\CreatorFileKind;
use App\Filament\Support\CreatorFileUploads;
use App\Filament\Support\DomainRules;
use App\Models\Creator;
use App\Models\CreatorAudienceReport;
use App\Models\CreatorFile;
use App\Models\User;
use App\Services\Creators\CreatorFiles;
use App\Services\Creators\CreatorProfiles;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Who follows the creator's profiles, as of a day and from a stated
 * source; a screenshot of the platform's insights is kept with its
 * figures and checked for malware before anyone opens it.
 */
class AudienceRelationManager extends RelationManager
{
    protected static string $relationship = 'audienceReports';

    protected static ?string $title = 'Audience';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('evidence'))
            ->defaultSort('as_of', 'desc')
            ->columns([
                TextColumn::make('handle')->label('Profile')->state(fn (CreatorAudienceReport $record): string => $record->platform->getLabel().' @'.$record->handle),
                TextColumn::make('as_of')->label('As of')->date('d M Y')->description(fn (CreatorAudienceReport $record): string => $record->source->getLabel()),
                TextColumn::make('followers')->numeric()->placeholder('—'),
                TextColumn::make('average_views')->label('Average views')->numeric()->placeholder('—'),
                TextColumn::make('engagement_rate')->label('Engagement')->suffix('%')->placeholder('—'),
                TextColumn::make('gender')
                    ->state(fn (CreatorAudienceReport $record): ?string => $record->female_percent === null && $record->male_percent === null ? null : collect([
                        $record->female_percent === null ? null : self::share($record->female_percent).' women',
                        $record->male_percent === null ? null : self::share($record->male_percent).' men',
                    ])->filter()->implode(' · '))
                    ->placeholder('—'),
                TextColumn::make('age_bands')
                    ->label('Largest age group')
                    ->state(fn (CreatorAudienceReport $record): ?string => $record->age_bands === null || $record->age_bands === [] ? null : collect($record->age_bands)->sortDesc()->map(fn (float|int $share, string $band): string => "{$band}: ".self::share((float) $share))->first())
                    ->placeholder('—'),
                TextColumn::make('top_cities')
                    ->label('Top cities')
                    ->state(fn (CreatorAudienceReport $record): ?string => $record->top_cities === null ? null : collect($record->top_cities)->take(3)->map(fn (array $city): string => $city['city'].' '.self::share((float) $city['percent']))->implode(' · '))
                    ->placeholder('—'),
                TextColumn::make('india_percent')->label('In India')->state(fn (CreatorAudienceReport $record): ?string => $record->india_percent === null ? null : self::share($record->india_percent))->placeholder('—'),
                TextColumn::make('evidence.scan_status')->label('Screenshot')->badge()->placeholder('—'),
            ])
            ->headerActions([
                Action::make('recordAudience')
                    ->label('Record audience')
                    ->icon(Heroicon::OutlinedUsers)
                    ->visible(fn (): bool => Gate::allows('create', CreatorAudienceReport::class))
                    ->modalWidth('3xl')
                    ->schema(fn (): array => [
                        Select::make('profile')->options(fn (): array => CreatorProfiles::options($this->creator()))->required(),
                        DatePicker::make('as_of')->label('Figures as of')->required()->default(fn (): string => CarbonImmutable::today(TenantContext::timezone())->toDateString()),
                        Select::make('source')->label('From')->options(CreatorAudienceSource::class)->required()->live(),
                        CreatorFileUploads::field('evidence', CreatorFileKind::Audience, CreatorFiles::EvidenceTypes)
                            ->label('Screenshot of the insights')
                            ->required(fn (Get $get): bool => self::source($get('source')) === CreatorAudienceSource::InsightsScreenshot),
                        TextInput::make('followers')->numeric()->integer()->minValue(0),
                        TextInput::make('average_views')->label('Average views per post')->numeric()->integer()->minValue(0),
                        TextInput::make('engagement_rate')->label('Engagement rate')->numeric()->minValue(0)->maxValue(100)->suffix('%'),
                        TextInput::make('india_percent')->label('Audience in India')->numeric()->minValue(0)->maxValue(100)->suffix('%'),
                        TextInput::make('female_percent')->label('Women')->numeric()->minValue(0)->maxValue(100)->suffix('%'),
                        TextInput::make('male_percent')->label('Men')->numeric()->minValue(0)->maxValue(100)->suffix('%'),
                        Fieldset::make('Age groups')
                            ->schema(array_map(fn (string $band): TextInput => TextInput::make("age_bands.{$band}")->label($band)->numeric()->minValue(0)->maxValue(100)->suffix('%'), CreatorAudienceReport::AgeBands))
                            ->columns(3)
                            ->columnSpanFull(),
                        Repeater::make('top_cities')
                            ->label('Top cities')
                            ->schema([
                                TextInput::make('city')->required()->maxLength(100),
                                TextInput::make('percent')->label('Share')->numeric()->minValue(0)->maxValue(100)->suffix('%')->required(),
                            ])
                            ->columns(2)
                            ->maxItems(10)
                            ->defaultItems(0)
                            ->addActionLabel('Add city')
                            ->columnSpanFull(),
                        Textarea::make('notes')
                            ->label(fn (Get $get): string => self::source($get('source')) === CreatorAudienceSource::CheckedByMember ? 'How you checked' : 'Notes')
                            ->required(fn (Get $get): bool => self::source($get('source')) === CreatorAudienceSource::CheckedByMember)
                            ->maxLength(1000)
                            ->columnSpanFull(),
                    ])
                    ->action(function (array $data): void {
                        $user = Filament::auth()->user();
                        assert($user instanceof User);

                        DomainRules::attempt(fn (): CreatorAudienceReport => app(CreatorProfiles::class)->recordAudience(
                            $this->creator(),
                            $data,
                            filled($data['evidence'] ?? null) ? (string) $data['evidence'] : null,
                            $data['evidence_name'] ?? null,
                            $user,
                        ));

                        Notification::make()->title('Audience recorded')->success()->send();
                    }),
            ])
            ->recordActions([
                CreatorFileUploads::downloadAction('downloadEvidence', 'Screenshot', fn (CreatorAudienceReport $record): ?CreatorFile => $record->evidence),
            ])
            ->emptyStateHeading('No audience figures yet')
            ->emptyStateDescription('Record who follows each profile, with a screenshot of the platform\'s insights where you have one.');
    }

    private static function share(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 1), '0'), '.').'%';
    }

    private static function source(mixed $value): ?CreatorAudienceSource
    {
        return $value instanceof CreatorAudienceSource ? $value : CreatorAudienceSource::tryFrom((string) $value);
    }

    private function creator(): Creator
    {
        $creator = $this->getOwnerRecord();
        assert($creator instanceof Creator);

        return $creator;
    }
}
