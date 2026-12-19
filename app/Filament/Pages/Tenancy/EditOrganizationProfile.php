<?php

namespace App\Filament\Pages\Tenancy;

use App\Enums\Feature;
use App\Enums\OperatingMode;
use App\Filament\Resources\DistributionPolicies\Schemas\DistributionPolicyForm;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\DistributionPolicy;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\TextGenerator;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\Entitlements;
use App\Services\Platform\OrganizationSecurity;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Organization settings for owners: name, timezone, currency, operating
 * mode, the alert address, working hours and holidays, the security rules
 * for its members and whether AI drafting is used. The plan and status are
 * shown only: they change through the subscription.
 */
class EditOrganizationProfile extends EditTenantProfile
{
    /**
     * Set while saving when AI drafting is being switched on (true) or off.
     */
    protected ?bool $aiSwitchedTo = null;

    /**
     * Set while saving when AI ideas and analysis are being switched on
     * (true) or off.
     */
    protected ?bool $aiAnalysisSwitchedTo = null;

    /**
     * Set while saving when the security rules change.
     *
     * @var array{from: array<string, mixed>, to: array<string, mixed>}|null
     */
    protected ?array $securityChange = null;

    public static function getLabel(): string
    {
        return 'Organization settings';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Organization')
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(120),
                        Select::make('operating_mode')
                            ->label('Operating mode')
                            ->options(OperatingMode::class)
                            ->required(),
                        Select::make('timezone')
                            ->options(fn (): array => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                            ->searchable()
                            ->required(),
                        TextInput::make('settings.alert_email')
                            ->label('Alert email')
                            ->email()
                            ->helperText('Integration alerts go here. Leave blank to alert the owners.'),
                        Select::make('settings.currency')
                            ->label('Currency')
                            ->options(InvoiceResource::Currencies)
                            ->required()
                            ->selectablePlaceholder(false)
                            ->helperText('Of loan and income amounts, and of billing unless its settings name another. Changing it converts nothing: amounts already recorded keep their number.'),
                    ])
                    ->columns(2),
                Section::make('Working hours')
                    ->description('Distribution policies can apply only during or outside these hours, the odd-hour pool releases its leads on a working day, and turnaround is counted in working days.')
                    ->schema([
                        CheckboxList::make('settings.working_hours.days')
                            ->label('Working days')
                            ->options(DistributionPolicyForm::Days)
                            ->columns(7)
                            ->requiredWith('settings.working_hours.from,settings.working_hours.to')
                            ->columnSpanFull(),
                        TextInput::make('settings.working_hours.from')
                            ->label('From')
                            ->placeholder('09:30')
                            ->regex(DistributionPolicyForm::TimePattern)
                            ->requiredWith('settings.working_hours.days,settings.working_hours.to'),
                        TextInput::make('settings.working_hours.to')
                            ->label('Until')
                            ->placeholder('18:30')
                            ->regex(DistributionPolicyForm::TimePattern)
                            ->requiredWith('settings.working_hours.days,settings.working_hours.from')
                            ->different('settings.working_hours.from')
                            ->helperText('In the organization\'s timezone. An end before the start runs past midnight. Leave all of it empty to set no working hours.'),
                        TagsInput::make('settings.holidays')
                            ->label('Holidays')
                            ->placeholder('2026-12-25')
                            ->nestedRecursiveRules(['date_format:Y-m-d'])
                            ->helperText('Dates as YYYY-MM-DD. Nobody works on them, whatever the day.')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Security')
                    ->description('Asked of everyone who opens this organization, client users included.')
                    ->schema([
                        Toggle::make('settings.security.require_two_factor')
                            ->label('Require two-factor authentication')
                            ->helperText(fn (Organization $record): string => self::twoFactorText($record))
                            ->rule(fn (Organization $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                                $user = Filament::auth()->user();

                                if ($value && ! OrganizationSecurity::requiresTwoFactor($record) && $user instanceof User && ! app(OrganizationSecurity::class)->hasTwoFactor($user)) {
                                    $fail('Set up two-factor authentication on your own profile first.');
                                }
                            }),
                        TextInput::make('settings.security.session_hours')
                            ->label('Sign in again after')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(OrganizationSecurity::MaxSessionHours)
                            ->suffix('hours')
                            ->placeholder('No limit')
                            ->helperText('Counted from the sign-in, also while someone keeps working. "Remember me" does not extend it.'),
                    ])
                    ->columns(2),
                Section::make('Lead review')
                    ->description('Leads that need a person appear in Leads → Review queue.')
                    ->schema([
                        TextInput::make('settings.review.quality_below')
                            ->label('Hold leads scoring below')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(100)
                            ->suffix('/ 100')
                            ->helperText('Leave blank to send every eligible lead to the LMS whatever its quality score.'),
                        Toggle::make('settings.review.data_problems')
                            ->label('Review leads with missing or invalid details')
                            ->helperText('Leads without a valid mobile or a name go to the queue to be corrected or rejected.'),
                    ])
                    ->columns(2),
                Section::make('Client onboarding')
                    ->description('New clients start with this checklist. Leave it empty to use the standard one.')
                    ->schema([
                        Repeater::make('settings.onboarding_checklist')
                            ->hiddenLabel()
                            ->simple(TextInput::make('title')->required()->maxLength(200))
                            ->reorderable()
                            ->maxItems(30)
                            ->defaultItems(0)
                            ->addActionLabel('Add step'),
                    ])
                    ->collapsible(),
                Section::make('AI drafting')
                    ->description('Members can ask the AI to suggest replies to reviews, copy for content and the summary of monthly client reports. Every suggestion is a draft: a member edits it, and it goes through the usual review or publishing step before anyone outside the team sees it.')
                    ->visible(fn (Organization $record): bool => app(Entitlements::class)->allows(Feature::AiDrafting, $record))
                    ->schema([
                        Toggle::make('settings.ai.enabled')
                            ->label('Use AI drafting')
                            ->disabled(fn (): bool => ! app(AiAssistant::class)->isConfigured())
                            ->helperText(fn (): string => app(AiAssistant::class)->isConfigured()
                                ? 'When on, the AI service ('.app(TextGenerator::class)->provider().') is sent, for each suggestion, the client\'s name and either the review being answered (its text, rating and platform), the content item\'s brief, format and platforms (with its draft and the reviewer\'s comment when it came back for changes), or a monthly report\'s totals (leads, ad spend, deliverables, posts, messages). Nothing about individual leads or contacts is sent, and nothing is sent until a member asks.'
                                : 'AI drafting is not set up on this server.')
                            ->live(),
                        Toggle::make('settings.ai.analysis')
                            ->label('Also use AI for ideas, analysis and questions')
                            ->visible(fn (Get $get): bool => app(AiAssistant::class)->isConfigured() && (bool) $get('settings.ai.enabled'))
                            ->helperText('When on, members can also ask the AI for content ideas (it is sent the client\'s name, the brand\'s description, voice and rules, and the titles of recent content); for an analysis of SEO, paid campaigns, social posts or a lead report (it is sent the client\'s name and those figures: totals by keyword, page, campaign, post or report row, with the texts of published posts); and to turn a question about leads into a report (it is sent the question and the names of your sources, products, clients, campaigns and teams, but no figures). No lead, contact or employee is sent, and a member checks every answer.'),
                        TextEntry::make('ai_usage')
                            ->label('Suggestions this month')
                            ->state(fn (Organization $record): string => self::aiUsage($record)),
                    ])
                    ->columns(2),
                Section::make('Subscription')
                    ->schema([
                        TextEntry::make('plan')->helperText('Change it under Administration, Subscription.'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('usage')
                            ->label('Usage this month')
                            ->state(fn (Organization $record): string => self::usage($record)),
                    ])
                    ->columns(3),
            ]);
    }

    /**
     * Reviewing leads with data problems is on unless switched off.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['settings']['review']['data_problems'] ??= true;
        $data['settings']['currency'] = $this->tenant->currency();

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['settings'] = [...$this->tenant->settings ?? [], ...$data['settings'] ?? []];

        if (array_key_exists('review', $data['settings'])) {
            $threshold = $data['settings']['review']['quality_below'] ?? null;
            $data['settings']['review'] = [
                'quality_below' => is_numeric($threshold) ? (int) $threshold : null,
                'data_problems' => (bool) ($data['settings']['review']['data_problems'] ?? true),
            ];
        }

        if (array_key_exists('onboarding_checklist', $data['settings'])) {
            $data['settings']['onboarding_checklist'] = collect((array) $data['settings']['onboarding_checklist'])->map(fn (mixed $title): string => trim((string) $title))->filter()->values()->all();
        }

        if (array_key_exists('ai', $data['settings'])) {
            $enabled = (bool) ($data['settings']['ai']['enabled'] ?? false);
            $analysis = (bool) ($data['settings']['ai']['analysis'] ?? false);
            $this->aiSwitchedTo = $enabled === AiAssistant::isSwitchedOnBy($this->tenant) ? null : $enabled;
            $this->aiAnalysisSwitchedTo = $analysis === AiAssistant::analysisIsSwitchedOnBy($this->tenant) ? null : $analysis;
            $data['settings']['ai'] = $this->aiSwitchedTo === null && $this->aiAnalysisSwitchedTo === null ? $this->tenant->settings['ai'] ?? ['enabled' => false] : [
                'enabled' => $enabled,
                'analysis' => $analysis,
                'changed_by_user_id' => Filament::auth()->id(),
                'changed_at' => now()->toIso8601String(),
            ];
        }

        if (array_key_exists('security', $data['settings'])) {
            $hours = $data['settings']['security']['session_hours'] ?? null;
            $data['settings']['security'] = [
                'require_two_factor' => (bool) ($data['settings']['security']['require_two_factor'] ?? false),
                'session_hours' => is_numeric($hours) ? (int) $hours : null,
            ];
            $before = ['require_two_factor' => OrganizationSecurity::requiresTwoFactor($this->tenant), 'session_hours' => OrganizationSecurity::sessionHours($this->tenant)];
            $this->securityChange = $data['settings']['security'] === $before ? null : ['from' => $before, 'to' => $data['settings']['security']];
        }

        if (array_key_exists('working_hours', $data['settings'])) {
            $data['settings']['working_hours'] = $this->workingHours((array) $data['settings']['working_hours']);
        }

        if (array_key_exists('holidays', $data['settings'])) {
            $data['settings']['holidays'] = collect((array) $data['settings']['holidays'])->map(fn (mixed $date): string => trim((string) $date))->filter()->unique()->sort()->values()->all();
        }

        return $data;
    }

    /**
     * The working hours as stored, null when left empty. They cannot be
     * removed while an active distribution policy follows them: it would
     * stop matching leads.
     *
     * @param  array<string, mixed>  $hours
     * @return array{days: list<int>, from: string, to: string}|null
     */
    private function workingHours(array $hours): ?array
    {
        $days = collect((array) ($hours['days'] ?? []))->map(fn (mixed $day): int => (int) $day)->values()->all();

        if ($days !== []) {
            return ['days' => $days, 'from' => (string) $hours['from'], 'to' => (string) $hours['to']];
        }

        $policy = DistributionPolicy::query()->where('is_active', true)->get()->first(fn (DistributionPolicy $policy): bool => filled($policy->conditions['schedule']['hours'] ?? null));

        if ($policy !== null) {
            throw ValidationException::withMessages(['data.settings.working_hours.days' => "The distribution policy \"{$policy->name}\" follows the working hours. Change or switch it off first."]);
        }

        return null;
    }

    /**
     * Changed security rules, and who switched a use of AI on or off (the
     * organization's consent to send data to the AI service), go in the
     * audit log.
     */
    protected function afterSave(): void
    {
        $user = Filament::auth()->user();

        if ($this->securityChange !== null) {
            app(AuditLogger::class)->log('organization.security_changed', 'Security rules changed', $this->tenant, $this->securityChange, $user instanceof User ? $user : null);
        }

        foreach (['ai' => ['AI drafting', $this->aiSwitchedTo], 'ai_analysis' => ['AI ideas and analysis', $this->aiAnalysisSwitchedTo]] as $use => [$name, $switchedTo]) {
            if ($switchedTo !== null) {
                app(AuditLogger::class)->log(
                    "organization.{$use}_".($switchedTo ? 'enabled' : 'disabled'),
                    "{$name} switched ".($switchedTo ? 'on' : 'off'),
                    $this->tenant,
                    [],
                    $user instanceof User ? $user : null,
                );
            }
        }
    }

    private static function twoFactorText(Organization $organization): string
    {
        $without = app(OrganizationSecurity::class)->membersWithoutTwoFactor($organization);

        return match ($without) {
            0 => 'Every active member has set it up.',
            1 => 'One active member has not set it up yet, and is sent to their profile to do it before opening the organization.',
            default => "{$without} active members have not set it up yet, and are sent to their profile to do it before opening the organization.",
        };
    }

    private static function aiUsage(Organization $organization): string
    {
        $allowance = $organization->plan->limit('ai_drafts_per_month');

        return number_format(app(AiAssistant::class)->usedThisMonth($organization)).' of '.($allowance === null ? 'unlimited' : number_format($allowance));
    }

    private static function usage(Organization $organization): string
    {
        $entitlements = app(Entitlements::class);
        $plan = $organization->plan;
        $format = fn (?int $limit): string => $limit === null ? 'unlimited' : number_format($limit);

        return sprintf(
            '%s of %s leads · %d of %s seats',
            number_format($entitlements->leadsThisMonth($organization)),
            $format($plan->limit('leads_per_month')),
            $entitlements->seatsUsed($organization),
            $format($plan->limit('seats')),
        );
    }
}
