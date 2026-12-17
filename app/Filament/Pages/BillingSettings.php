<?php

namespace App\Filament\Pages;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Enums\TaxMode;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Services\Finance\BillingProfile;
use App\Services\Platform\Entitlements;
use App\Support\Finance\Gstin;
use App\Support\Finance\GstStates;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Who invoices and how: legal name, address, tax registration and state,
 * tax mode and default rate, numbering prefix, payment terms and
 * instructions, and overdue reminders. Kept in the organization's
 * `settings.billing`; issued invoices keep the details they were issued
 * with.
 *
 * @property-read Schema $form
 */
class BillingSettings extends Page
{
    protected string $view = 'filament.pages.billing-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 9;

    protected static ?string $title = 'Billing settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Finance) && Gate::allows(Permission::ManageFinance->value);
    }

    public function mount(): void
    {
        $profile = BillingProfile::for(TenantContext::organization());

        $this->form->fill([
            'legal_name' => $profile->legalName,
            'address' => $profile->address,
            'tax_mode' => $profile->taxMode->value,
            'tax_id' => $profile->taxId,
            'state_code' => $profile->stateCode,
            'tax_label' => $profile->taxLabel,
            'default_tax_rate' => $profile->defaultTaxRate,
            'default_sac_code' => $profile->defaultSacCode,
            'invoice_prefix' => $profile->invoicePrefix,
            'credit_note_prefix' => $profile->creditNotePrefix,
            'payment_terms_days' => $profile->paymentTermsDays,
            'currency' => $profile->currency,
            'payment_instructions' => $profile->paymentInstructions,
            'overdue_reminders' => $profile->sendsOverdueReminders,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $isGst = fn (Get $get): bool => self::mode($get('tax_mode')) === TaxMode::Gst;

        return $schema
            ->components([
                Form::make([
                    Section::make('Your business')
                        ->schema([
                            TextInput::make('legal_name')->label('Legal name')->required()->maxLength(200),
                            Textarea::make('address')->rows(3)->required()->maxLength(1000),
                        ])
                        ->columns(2),
                    Section::make('Tax')
                        ->schema([
                            Radio::make('tax_mode')->label('How invoices are taxed')->options(TaxMode::class)->required()->live()->columnSpanFull(),
                            TextInput::make('tax_id')
                                ->label(fn (Get $get): string => $isGst($get) ? 'GSTIN' : 'Tax ID')
                                ->maxLength(30)
                                ->required($isGst)
                                ->rules([fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    if (self::mode($get('tax_mode')) === TaxMode::Gst && ! Gstin::isValid((string) $value)) {
                                        $fail('Enter a valid 15-character GSTIN.');
                                    }
                                }]),
                            Select::make('state_code')
                                ->label('State')
                                ->options(GstStates::options())
                                ->searchable()
                                ->required($isGst)
                                ->visible($isGst)
                                ->rules([fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    $registered = Gstin::stateCode((string) $get('tax_id'));

                                    if ($registered !== null && GstStates::code($value) !== $registered) {
                                        $fail('Your GSTIN is registered in '.GstStates::name($registered).'.');
                                    }
                                }]),
                            TextInput::make('tax_label')
                                ->label('Tax name')
                                ->placeholder('VAT')
                                ->maxLength(20)
                                ->required(fn (Get $get): bool => self::mode($get('tax_mode')) === TaxMode::Simple)
                                ->visible(fn (Get $get): bool => self::mode($get('tax_mode')) === TaxMode::Simple),
                            TextInput::make('default_tax_rate')
                                ->label('Default tax rate (%)')
                                ->numeric()
                                ->minValue(0)
                                ->maxValue(100)
                                ->step(0.01)
                                ->visible(fn (Get $get): bool => self::mode($get('tax_mode')) !== TaxMode::None),
                            TextInput::make('default_sac_code')->label('Default SAC/HSN code')->maxLength(10)->visible($isGst),
                        ])
                        ->columns(3),
                    Section::make('Invoices')
                        ->schema([
                            TextInput::make('invoice_prefix')
                                ->label('Number prefix')
                                ->maxLength(5)
                                ->regex('/^[A-Za-z0-9]*$/')
                                ->helperText('Letters and digits, up to 5. Numbers run per financial year (GST) or calendar year: FE/26-27/0001.'),
                            TextInput::make('credit_note_prefix')
                                ->label('Credit note prefix')
                                ->required()
                                ->maxLength(5)
                                ->regex('/^[A-Za-z0-9]+$/')
                                ->rules([fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    if (strtoupper((string) $value) === strtoupper((string) $get('invoice_prefix'))) {
                                        $fail('Use a prefix different from the invoice prefix, so credit notes have their own numbers.');
                                    }
                                }])
                                ->helperText('Credit notes are numbered in their own series: CN/26-27/0001.'),
                            Select::make('currency')->label('Default currency')->options(InvoiceResource::Currencies)->required()->selectablePlaceholder(false),
                            TextInput::make('payment_terms_days')->label('Payment due in (days)')->integer()->minValue(0)->maxValue(365)->required(),
                            Textarea::make('payment_instructions')
                                ->label('How to pay')
                                ->rows(3)
                                ->maxLength(2000)
                                ->placeholder('Bank name, account number, IFSC, UPI ID')
                                ->columnSpanFull(),
                            Toggle::make('overdue_reminders')
                                ->label('Remind clients of overdue invoices')
                                ->helperText('Emails the client\'s portal users and primary contact 1, 7, 14 and 30 days after an invoice falls due, while a balance is unpaid.')
                                ->columnSpanFull(),
                        ])
                        ->columns(3),
                ])
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')->label('Save')->submit('save'),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        $data = $this->form->getState();
        $organization = TenantContext::organization();
        $mode = self::mode($data['tax_mode'] ?? null) ?? TaxMode::None;

        $organization->forceFill(['settings' => [...$organization->settings ?? [], 'billing' => [
            'legal_name' => trim((string) $data['legal_name']),
            'address' => trim((string) $data['address']),
            'tax_mode' => $mode->value,
            'tax_id' => filled($data['tax_id'] ?? null) ? ($mode === TaxMode::Gst ? Gstin::normalise($data['tax_id']) : trim((string) $data['tax_id'])) : null,
            'state_code' => $mode === TaxMode::Gst ? GstStates::code($data['state_code'] ?? null) : null,
            'tax_label' => $mode === TaxMode::Simple ? trim((string) ($data['tax_label'] ?? '')) : null,
            'default_tax_rate' => $mode === TaxMode::None ? 0 : (float) ($data['default_tax_rate'] ?? 0),
            'default_sac_code' => $mode === TaxMode::Gst && filled($data['default_sac_code'] ?? null) ? trim((string) $data['default_sac_code']) : null,
            'invoice_prefix' => strtoupper((string) ($data['invoice_prefix'] ?? '')),
            'credit_note_prefix' => strtoupper((string) $data['credit_note_prefix']),
            'payment_terms_days' => (int) $data['payment_terms_days'],
            'currency' => (string) $data['currency'],
            'payment_instructions' => filled($data['payment_instructions'] ?? null) ? trim((string) $data['payment_instructions']) : null,
            'overdue_reminders' => (bool) ($data['overdue_reminders'] ?? false),
        ]]])->save();

        Notification::make()->title('Billing settings saved')->success()->send();
    }

    private static function mode(mixed $value): ?TaxMode
    {
        return $value instanceof TaxMode ? $value : TaxMode::tryFrom((string) $value);
    }
}
