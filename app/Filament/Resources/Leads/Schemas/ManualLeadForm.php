<?php

namespace App\Filament\Resources\Leads\Schemas;

use App\Enums\LeadChannel;
use App\Enums\SourceDriver;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Services\Intake\ManualLeadEntry;
use App\Support\PhoneNumber;
use App\Support\Tenancy\TenantContext;
use Closure;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The "Add lead" form: a lead taken down by phone, at a walk-in, from a
 * referral or at an event. ManualLeadEntry validates it again.
 */
class ManualLeadForm
{
    /**
     * @return list<Component>
     */
    public static function components(): array
    {
        return [
            Section::make('How the lead reached you')
                ->schema([
                    Select::make('channel')
                        ->options(collect(LeadChannel::manualEntry())->mapWithKeys(fn (LeadChannel $channel): array => [$channel->value => $channel->getLabel()])->all())
                        ->default(LeadChannel::Phone->value)
                        ->required(),
                    Select::make('lead_source_id')
                        ->label('Lead source')
                        ->options(fn (): array => self::sourceOptions())
                        ->default(fn (): ?int => LeadSource::query()->where('is_active', true)->where('driver', SourceDriver::ManualEntry)->orderBy('id')->value('id'))
                        ->helperText('The source decides whether the lead goes to the LMS or waits for review.')
                        ->required(),
                    Select::make('workspace_id')
                        ->label('Workspace')
                        ->options(fn (): array => ClientRequestResource::workspaceOptions())
                        ->placeholder('The source\'s workspace, or the default one')
                        ->required(fn (): bool => TenantContext::workspaceIds() !== null)
                        ->visible(fn (): bool => count(ClientRequestResource::workspaceOptions()) > 1 || TenantContext::workspaceIds() !== null),
                    TextInput::make('campaign')
                        ->label('Campaign or event')
                        ->maxLength(255)
                        ->placeholder('Home loan mela, March 2027')
                        ->helperText('Shown in attribution reports as the campaign.'),
                ])
                ->columns(2),
            Section::make('Customer')
                ->schema([
                    TextInput::make('name')->required()->maxLength(150),
                    TextInput::make('mobile')
                        ->tel()
                        ->maxLength(30)
                        ->requiredWithout('email')
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (filled($value) && PhoneNumber::normalise((string) $value) === null) {
                                $fail('Enter a valid 10-digit Indian mobile number.');
                            }
                        }),
                    TextInput::make('email')->email()->maxLength(191)->requiredWithout('mobile'),
                    TextInput::make('city')->maxLength(100),
                    TextInput::make('state')->maxLength(100),
                    TextInput::make('pincode')->maxLength(6)->regex('/^\d{6}$/')->validationMessages(['regex' => 'The pincode must be 6 digits.']),
                ])
                ->columns(3),
            Section::make('Enquiry')
                ->schema([
                    Select::make('product')
                        ->label('Loan product')
                        ->options(fn (): array => LoanProduct::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->pluck('name', 'code')->all())
                        ->placeholder('Not known yet'),
                    TextInput::make('amount')->label('Amount ('.TenantContext::currency().')')->numeric()->minValue(0)->maxValue(99_999_999_999),
                    TextInput::make('employment_type')->label('Employment')->maxLength(40)->placeholder('Salaried, self-employed…'),
                    TextInput::make('monthly_income')->label('Monthly income ('.TenantContext::currency().')')->numeric()->minValue(0)->maxValue(99_999_999_999),
                    TextInput::make('company_name')->label('Employer or business')->maxLength(191),
                    Textarea::make('notes')->rows(3)->maxLength(5000)->columnSpanFull(),
                ])
                ->columns(3),
            Section::make('Consent')
                ->schema([
                    Radio::make('consent')
                        ->label('Did the customer agree to be contacted about this enquiry?')
                        ->options([
                            ManualLeadEntry::ConsentGranted => 'Yes, they agreed',
                            ManualLeadEntry::ConsentDenied => 'No, they refused',
                            ManualLeadEntry::ConsentNotAsked => 'Not asked',
                        ])
                        ->required()
                        ->live(),
                    Textarea::make('consent_wording')
                        ->label('What they were told or agreed to')
                        ->rows(2)
                        ->maxLength(2000)
                        ->visible(fn (Get $get): bool => in_array($get('consent'), [ManualLeadEntry::ConsentGranted, ManualLeadEntry::ConsentDenied], true)),
                    Radio::make('marketing_consent')
                        ->label('Did they agree to receive offers and news (marketing)?')
                        ->helperText('Asked separately. Marketing campaigns reach only people who said yes.')
                        ->options([
                            ManualLeadEntry::ConsentGranted => 'Yes, they agreed',
                            ManualLeadEntry::ConsentDenied => 'No, they refused',
                            ManualLeadEntry::ConsentNotAsked => 'Not asked',
                        ])
                        ->default(ManualLeadEntry::ConsentNotAsked)
                        ->required()
                        ->live(),
                    Textarea::make('marketing_consent_wording')
                        ->label('What they were told or agreed to about marketing')
                        ->rows(2)
                        ->maxLength(2000)
                        ->visible(fn (Get $get): bool => in_array($get('marketing_consent'), [ManualLeadEntry::ConsentGranted, ManualLeadEntry::ConsentDenied], true)),
                    Radio::make('ad_measurement_consent')
                        ->label('Did they agree to their progress being shared with ad platforms (Google, Meta) to measure ads?')
                        ->helperText('Asked separately. Only leads that said yes are reported to the client\'s ad accounts.')
                        ->options([
                            ManualLeadEntry::ConsentGranted => 'Yes, they agreed',
                            ManualLeadEntry::ConsentDenied => 'No, they refused',
                            ManualLeadEntry::ConsentNotAsked => 'Not asked',
                        ])
                        ->default(ManualLeadEntry::ConsentNotAsked)
                        ->required()
                        ->live(),
                    Textarea::make('ad_measurement_consent_wording')
                        ->label('What they were told or agreed to about sharing with ad platforms')
                        ->rows(2)
                        ->maxLength(2000)
                        ->visible(fn (Get $get): bool => in_array($get('ad_measurement_consent'), [ManualLeadEntry::ConsentGranted, ManualLeadEntry::ConsentDenied], true)),
                ]),
        ];
    }

    /**
     * Active sources, those meant for manual entry first.
     *
     * @return array<int, string>
     */
    private static function sourceOptions(): array
    {
        return LeadSource::query()
            ->where('is_active', true)
            ->orderByRaw('case when driver = ? then 0 else 1 end', [SourceDriver::ManualEntry->value])
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
