<?php

namespace App\Filament\Resources\Leads\Schemas;

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentStatus;
use App\Models\Lead;
use App\Services\Consent\ConsentLedger;
use App\Services\Distribution\EligibilityPolicy;
use App\Support\Tenancy\TenantContext;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Contact details are always masked here; the page's audited "Reveal"
 * action is the only way to see them in full.
 */
class LeadInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $currency = TenantContext::currency();

        return $schema
            ->columns(3)
            ->components([
                Group::make([
                    Section::make('Lead')
                        ->schema([
                            TextEntry::make('reference')->copyable()->weight('bold'),
                            TextEntry::make('central_lead_id')->label('Central lead ID')->copyable()->fontFamily('mono'),
                            TextEntry::make('received_at')->label('Received')->dateTime(),
                            TextEntry::make('source.name')->label('Source'),
                            TextEntry::make('channel')->badge(),
                            TextEntry::make('product')
                                ->label('Loan product')
                                ->state(fn (Lead $record): ?string => $record->product?->name ?? $record->product_name)
                                ->placeholder('Not specified'),
                            TextEntry::make('requested_amount')->label('Requested amount')->money($currency)->placeholder('-'),
                            TextEntry::make('submissions_count')->label('Submissions'),
                            TextEntry::make('last_submission_at')->label('Last submission')->dateTime()->placeholder('-'),
                        ])
                        ->columns(3),
                    Section::make('Review')
                        ->schema([
                            TextEntry::make('review_status')->label('Status')->badge(),
                            TextEntry::make('review_reason')->label('Why')->placeholder('-'),
                            TextEntry::make('review_rejection_reason')->label('Rejected as')->placeholder('-'),
                            TextEntry::make('reviewer.name')->label('Reviewed by')->placeholder('-'),
                            TextEntry::make('reviewed_at')->label('Reviewed')->dateTime()->placeholder('-'),
                            TextEntry::make('review_note')->label('Note')->placeholder('-')->columnSpanFull(),
                        ])
                        ->columns(5)
                        ->visible(fn (Lead $record): bool => $record->review_status !== null),
                    Section::make('Customer')
                        ->schema([
                            TextEntry::make('contact.erased_at')
                                ->label('Personal data erased')
                                ->dateTime()
                                ->color('danger')
                                ->visible(fn (Lead $record): bool => $record->isErased())
                                ->columnSpanFull(),
                            TextEntry::make('customer_name')->label('Name')->placeholder('-'),
                            TextEntry::make('masked_mobile')
                                ->label('Mobile')
                                ->state(fn (Lead $record): ?string => $record->contact?->maskedMobile())
                                ->placeholder('-'),
                            TextEntry::make('masked_email')
                                ->label('Email')
                                ->state(fn (Lead $record): ?string => $record->contact?->maskedEmail())
                                ->placeholder('-'),
                            TextEntry::make('city')->placeholder('-'),
                            TextEntry::make('state')->placeholder('-'),
                            TextEntry::make('pincode')->placeholder('-'),
                            TextEntry::make('employment_type')->label('Employment')->placeholder('-'),
                            TextEntry::make('monthly_income')->money($currency)->placeholder('-'),
                            TextEntry::make('company_name')->placeholder('-'),
                            TextEntry::make('business_name')->placeholder('-'),
                        ])
                        ->columns(3),
                    Section::make('Sales progress')
                        ->description(fn (Lead $record): string => $record->lms_record_id !== null
                            ? 'Reported by the LMS, which is the source of truth.'
                            : 'Reported by the LMS once the lead is in one; until then, recorded by the team.')
                        ->schema([
                            TextEntry::make('lms_milestone')->label('Milestone')->badge()->placeholder('-'),
                            TextEntry::make('lms_outcome')->label('Outcome')->badge()->placeholder('-'),
                            TextEntry::make('lms_status_label')->label('LMS status')->placeholder('-'),
                            TextEntry::make('lmsState.assignee_name')->label('Assigned to')->placeholder('-'),
                            TextEntry::make('lmsState.manager_name')->label('Manager')->placeholder('-'),
                            TextEntry::make('lmsState.team_leader_name')->label('Team leader')->placeholder('-'),
                            TextEntry::make('lmsState.caller_name')->label('Caller / ARO')->placeholder('-'),
                            TextEntry::make('lmsState.lender')->label('Lender')->placeholder('-'),
                            TextEntry::make('lmsState.approved_amount')->label('Approved amount')->money($currency)->placeholder('-'),
                            TextEntry::make('lmsState.approved_at')->label('Approved')->dateTime()->placeholder('-'),
                            TextEntry::make('lmsState.disbursed_amount')->label('Disbursed amount')->money($currency)->placeholder('-'),
                            TextEntry::make('lmsState.disbursed_at')->label('Disbursed')->dateTime()->placeholder('-'),
                            TextEntry::make('lmsState.last_event_type')->label('Last LMS event')->placeholder('-'),
                            TextEntry::make('lms_synced_at')->label('Last synchronised')->since()->placeholder('Never'),
                        ])
                        ->columns(3),
                    Section::make('Attribution')
                        ->description('First touch. Every submission is a touchpoint: see "Submissions and touchpoints" below.')
                        ->schema([
                            TextEntry::make('firstAttribution.utm_source')->label('UTM source')->placeholder('-'),
                            TextEntry::make('firstAttribution.utm_medium')->label('UTM medium')->placeholder('-'),
                            TextEntry::make('firstAttribution.utm_campaign')->label('UTM campaign')->placeholder('-'),
                            TextEntry::make('firstAttribution.page_path')->label('Page')->placeholder('-'),
                            TextEntry::make('firstAttribution.platform')->label('Platform')->placeholder('-'),
                            TextEntry::make('firstAttribution.campaign_name')->label('Campaign')->placeholder('-'),
                            TextEntry::make('firstAttribution.adset_name')->label('Ad set')->placeholder('-'),
                            TextEntry::make('firstAttribution.ad_name')->label('Ad')->placeholder('-'),
                            TextEntry::make('firstAttribution.form_name')->label('Form')->placeholder('-'),
                        ])
                        ->columns(3)
                        ->collapsible(),
                ])->columnSpan(2),
                Group::make([
                    Section::make('Distribution')
                        ->schema([
                            TextEntry::make('distribution_status')->label('Status')->badge(),
                            TextEntry::make('distribution_reason')
                                ->label('Reason')
                                ->formatStateUsing(fn (?string $state): ?string => EligibilityPolicy::reasonLabel($state))
                                ->placeholder('-'),
                            TextEntry::make('lms_accepted_at')->label('Accepted by LMS')->dateTime()->placeholder('-'),
                            TextEntry::make('assignment_status')->label('Assignment')->badge()->placeholder('-'),
                            TextEntry::make('quality_score')
                                ->label('Quality score')
                                ->badge()
                                ->color(fn (?int $state): string => match (true) {
                                    $state === null => 'gray',
                                    $state >= 70 => 'success',
                                    $state >= 40 => 'warning',
                                    default => 'danger',
                                })
                                ->formatStateUsing(fn (?int $state): string => $state === null ? 'Not scored' : $state.' / 100')
                                ->hintIcon('heroicon-o-information-circle')
                                ->hintIconTooltip(fn (Lead $record): string => self::qualityExplanation($record))
                                ->placeholder('Not scored'),
                            TextEntry::make('lead_contact_consent')
                                ->label('Consent to contact')
                                ->state(fn (Lead $record): ?string => app(ConsentLedger::class)->current($record->contact_id, ConsentPurpose::LeadContact, ConsentChannel::Call)?->status->getLabel())
                                ->badge()
                                ->color(fn (?string $state): string => $state === ConsentStatus::Granted->getLabel() ? 'success' : 'danger')
                                ->placeholder('Not recorded'),
                        ]),
                    Section::make('Identifiers')
                        ->description('Each system keeps its own ID.')
                        ->schema([
                            TextEntry::make('website_lead_id')->label('Website lead ID')->copyable()->placeholder('-'),
                            TextEntry::make('meta_lead_id')->label('Meta lead ID')->copyable()->placeholder('-'),
                            TextEntry::make('external_source_id')->label('Other external ID')->placeholder('-'),
                            TextEntry::make('lms_record')
                                ->label('LMS record')
                                ->state(fn (Lead $record): ?string => $record->lms_record_id === null ? null : "{$record->lms_record_type} #{$record->lms_record_id}")
                                ->placeholder('-'),
                            TextEntry::make('lmsState.lms_lead_id')->label('LMS lead ID')->placeholder('-'),
                            TextEntry::make('lmsState.lms_application_id')->label('LMS application ID')->placeholder('-'),
                        ]),
                ])->columnSpan(1),
            ]);
    }

    /**
     * The factors behind the score, one per line.
     */
    private static function qualityExplanation(Lead $record): string
    {
        $factors = collect((array) $record->quality_factors)
            ->map(fn (array $factor): string => sprintf('%+d %s', $factor['points'], $factor['label']));

        return $factors->isEmpty() ? 'No factor scored.' : $factors->implode("\n");
    }
}
