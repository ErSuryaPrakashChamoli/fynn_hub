<?php

namespace App\Filament\Pages\Tenancy;

use App\Enums\Feature;
use App\Enums\OperatingMode;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\TextGenerator;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\Entitlements;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Organization settings for owners: name, timezone, operating mode, the
 * alert address and whether AI drafting is used. Plan and status are
 * platform decisions: only a platform administrator can change them, and
 * the server enforces it.
 */
class EditOrganizationProfile extends EditTenantProfile
{
    /**
     * Set while saving when AI drafting is being switched on (true) or off.
     */
    protected ?bool $aiSwitchedTo = null;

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
                        TagsInput::make('settings.holidays')
                            ->label('Holidays')
                            ->placeholder('2026-12-25')
                            ->nestedRecursiveRules(['date_format:Y-m-d'])
                            ->helperText('Dates as YYYY-MM-DD. Distribution policies can apply all day or not at all on these dates; the odd-hour pool releases leads on the next working morning.')
                            ->columnSpanFull(),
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
                                : 'AI drafting is not set up on this server.'),
                        TextEntry::make('ai_usage')
                            ->label('Suggestions this month')
                            ->state(fn (Organization $record): string => self::aiUsage($record)),
                    ])
                    ->columns(2),
                Section::make('Subscription')
                    ->schema([
                        Select::make('plan')
                            ->options(Plan::class)
                            ->required()
                            ->disabled(fn (): bool => ! self::isPlatformAdmin()),
                        Select::make('status')
                            ->options(OrganizationStatus::class)
                            ->required()
                            ->disabled(fn (): bool => ! self::isPlatformAdmin()),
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

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! self::isPlatformAdmin()) {
            unset($data['plan'], $data['status']);
        }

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
            $this->aiSwitchedTo = $enabled === AiAssistant::isSwitchedOnBy($this->tenant) ? null : $enabled;
            $data['settings']['ai'] = $this->aiSwitchedTo === null ? $this->tenant->settings['ai'] ?? ['enabled' => false] : [
                'enabled' => $enabled,
                'changed_by_user_id' => Filament::auth()->id(),
                'changed_at' => now()->toIso8601String(),
            ];
        }

        if (array_key_exists('holidays', $data['settings'])) {
            $data['settings']['holidays'] = collect((array) $data['settings']['holidays'])->map(fn (mixed $date): string => trim((string) $date))->filter()->unique()->sort()->values()->all();
        }

        return $data;
    }

    /**
     * Who switched AI drafting on or off: the organization's consent to send
     * data to the AI service, so it goes in the audit log.
     */
    protected function afterSave(): void
    {
        if ($this->aiSwitchedTo !== null) {
            $user = Filament::auth()->user();
            app(AuditLogger::class)->log(
                $this->aiSwitchedTo ? 'organization.ai_enabled' : 'organization.ai_disabled',
                $this->aiSwitchedTo ? 'AI drafting switched on' : 'AI drafting switched off',
                $this->tenant,
                [],
                $user instanceof User ? $user : null,
            );
        }
    }

    private static function isPlatformAdmin(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->isPlatformAdmin();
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
