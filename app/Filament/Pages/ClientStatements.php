<?php

namespace App\Filament\Pages;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\Workspace;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\ClientStatement;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * A client's statement of account over a period: balance brought forward,
 * invoices, payments and credit notes with the running balance, what is
 * owed at the end aged by days past due, and the unpaid invoices. Printed
 * or saved as PDF to send.
 *
 * @property-read Schema $form
 */
class ClientStatements extends Page
{
    protected string $view = 'filament.pages.client-statements';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Client statements';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Finance) && Gate::allows(Permission::ViewFinance->value);
    }

    public function mount(): void
    {
        $today = CarbonImmutable::today(TenantContext::timezone());
        $clients = self::clientOptions();
        $client = request()->integer('client');
        $currency = request()->string('currency')->toString();

        $this->form->fill([
            'workspace_id' => array_key_exists($client, $clients) ? $client : array_key_first($clients),
            'from' => $today->subMonths(2)->startOfMonth()->toDateString(),
            'to' => $today->toDateString(),
            'currency' => array_key_exists($currency, InvoiceResource::Currencies) ? $currency : BillingProfile::for(TenantContext::organization())->currency,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client')
                            ->options(fn (): array => self::clientOptions())
                            ->searchable()
                            ->required()
                            ->live(),
                        DatePicker::make('from')->required()->live()->beforeOrEqual('to'),
                        DatePicker::make('to')->required()->live(),
                        Select::make('currency')->options(InvoiceResource::Currencies)->required()->selectablePlaceholder(false)->live(),
                    ])
                    ->columns(['sm' => 2, 'lg' => 4])
                    ->extraAttributes(['class' => 'fi-report-filters']),
            ])
            ->statePath('filters');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')
                ->label('Print or save as PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->alpineClickHandler('window.print()'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $workspace = Workspace::query()->whereKey(array_keys(self::clientOptions()))->find($this->filters['workspace_id'] ?? null);
        $from = $this->date('from');
        $to = $this->date('to');

        if ($workspace === null || $from === null || $to === null || $from->gt($to)) {
            return ['statement' => null, 'workspace' => null];
        }

        $profile = BillingProfile::for(TenantContext::organization());

        return [
            'workspace' => $workspace,
            'statement' => app(ClientStatement::class)->for($workspace, $from, $to, (string) ($this->filters['currency'] ?? $profile->currency)),
            'from' => $from,
            'to' => $to,
            'seller' => $profile->legalName,
            'buckets' => ClientStatement::Buckets,
        ];
    }

    /**
     * Every client the member can see, former ones included: their
     * statements still matter.
     *
     * @return array<int, string>
     */
    private static function clientOptions(): array
    {
        $visible = TenantContext::workspaceIds();

        return Workspace::query()
            ->when($visible !== null, fn (Builder $query) => $query->whereKey($visible))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    private function date(string $key): ?CarbonImmutable
    {
        $value = $this->filters[$key] ?? null;

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::parse($value) : null;
    }
}
