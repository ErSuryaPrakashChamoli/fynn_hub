<?php

namespace App\Filament\Resources\DistributionPolicies\Pages;

use App\Filament\Resources\DistributionPolicies\DistributionPolicyResource;
use App\Models\DistributionPolicy;
use App\Services\Distribution\DistributionReplay;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Replays past leads through the policy's saved version, to see before
 * switching it on (or after changing it) which leads it would take and
 * who would get them. Nothing is saved and the LMS is not asked.
 *
 * @property-read Schema $form
 */
class ReplayDistributionPolicy extends Page
{
    use InteractsWithRecord;

    protected static string $resource = DistributionPolicyResource::class;

    protected string $view = 'filament.resources.distribution-policies.replay';

    protected static ?string $breadcrumb = 'Replay';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * The last replay's result, as DistributionReplay gives it.
     *
     * @var array<string, mixed>|null
     */
    public ?array $result = null;

    /**
     * Only members who may change the policy replay it, on every request.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record instanceof DistributionPolicy && static::getResource()::canEdit($record);
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $today = CarbonImmutable::now(TenantContext::timezone());
        $this->form->fill(['from' => $today->subDays(30)->toDateString(), 'until' => $today->toDateString(), 'seed' => 1]);
    }

    public function getTitle(): string
    {
        /** @var DistributionPolicy $policy */
        $policy = $this->getRecord();

        return 'Replay '.$policy->name.' v'.$policy->current_version;
    }

    public function form(Schema $schema): Schema
    {
        $today = fn (): string => CarbonImmutable::now(TenantContext::timezone())->toDateString();

        return $schema
            ->components([
                Section::make()
                    ->description('Leads that were routed and received on these days, run through the saved version as if it had been active.')
                    ->columns(3)
                    ->schema([
                        DatePicker::make('from')->required()->maxDate($today),
                        DatePicker::make('until')->required()->afterOrEqual('from')->maxDate($today),
                        TextInput::make('seed')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(2_147_483_647)
                            ->required()
                            ->helperText('The same seed gives the same weighted draws.'),
                    ]),
            ])
            ->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('replay')
                ->label('Replay')
                ->icon(Heroicon::OutlinedPlay)
                ->action(fn () => $this->replay()),
        ];
    }

    public function replay(): void
    {
        $data = $this->form->getState();
        /** @var DistributionPolicy $policy */
        $policy = $this->getRecord();
        $version = $policy->currentVersion()->first();

        $this->result = $version === null ? null : app(DistributionReplay::class)->replay(
            $version,
            CarbonImmutable::parse($data['from']),
            CarbonImmutable::parse($data['until']),
            (int) $data['seed'],
        );
    }
}
