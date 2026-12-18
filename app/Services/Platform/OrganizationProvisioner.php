<?php

namespace App\Services\Platform;

use App\Enums\LeadChannel;
use App\Enums\OperatingMode;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Enums\SourceDriver;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates a ready-to-use organization: the tenant row, its default
 * workspace, the standard lead sources, the fallback product and (when
 * given) its first owner.
 */
class OrganizationProvisioner
{
    /**
     * Panel paths an organization slug must never shadow.
     *
     * @var list<string>
     */
    public const array ReservedSlugs = ['new', 'login', 'logout', 'profile', 'password-reset', 'email-verification', 'multi-factor-authentication', 'register', 'invitations', 'signup'];

    public function __construct(private WorkspaceManager $workspaces, private SubscriptionManager $subscriptions) {}

    /**
     * @param  array{name: string, operating_mode: OperatingMode|string, plan?: Plan|string, timezone?: string, slug?: string}  $attributes
     */
    public function provision(array $attributes, ?User $owner = null): Organization
    {
        return DB::transaction(function () use ($attributes, $owner): Organization {
            $organization = Organization::query()->create([
                'name' => $attributes['name'],
                'slug' => $attributes['slug'] ?? $this->uniqueSlug($attributes['name']),
                'operating_mode' => $attributes['operating_mode'],
                'plan' => $attributes['plan'] ?? Plan::Trial,
                'status' => OrganizationStatus::Active,
                'timezone' => $attributes['timezone'] ?? 'Asia/Kolkata',
                'trial_ends_at' => ($attributes['plan'] ?? Plan::Trial) === Plan::Trial ? now()->addDays((int) config('fynnhub.subscriptions.trial_days')) : null,
            ]);

            $this->workspaces->defaultFor($organization);
            $this->subscriptions->for($organization);

            TenantContext::run($organization, function (): void {
                $this->createStarterSources();

                LoanProduct::query()->firstOrCreate(['code' => 'unspecified'], [
                    'name' => 'Not specified',
                    'is_active' => true,
                    'sort_order' => 1000,
                ]);
            });

            if ($owner !== null) {
                Membership::query()->create([
                    'organization_id' => $organization->getKey(),
                    'user_id' => $owner->getKey(),
                    'role' => UserRole::Owner,
                    'workspace_access' => WorkspaceAccess::All,
                    'is_active' => true,
                    'joined_at' => now(),
                ]);

                $owner->forgetResolvedMemberships();
            }

            return $organization;
        });
    }

    /**
     * The organization the platform starts with (FynnEdge by default),
     * created as an enterprise business when it does not exist yet.
     */
    public function ensureDefault(): Organization
    {
        $slug = (string) config('fynnhub.default_organization.slug');

        return Organization::query()->where('slug', $slug)->first()
            ?? $this->provision([
                'name' => (string) config('fynnhub.default_organization.name'),
                'slug' => $slug,
                'operating_mode' => OperatingMode::Business,
                'plan' => Plan::Enterprise,
            ]);
    }

    private function createStarterSources(): void
    {
        $sources = [
            LeadSource::Website => ['Website', LeadChannel::Website, SourceDriver::PartnerApiV1, 'Website forms posting leads through the FLI lead API.'],
            LeadSource::Facebook => ['Facebook Lead Ads', LeadChannel::Facebook, SourceDriver::MetaLeadAds, 'Instant Form leads from Facebook.'],
            LeadSource::Instagram => ['Instagram Lead Ads', LeadChannel::Instagram, SourceDriver::MetaLeadAds, 'Instant Form leads from Instagram ads.'],
            LeadSource::PartnerApi => ['Partner API', LeadChannel::PartnerApi, SourceDriver::PartnerApiV1, 'Other systems posting leads in FLI\'s canonical format.'],
            LeadSource::ManualImport => ['Manual import', LeadChannel::ManualImport, SourceDriver::CsvImport, 'Leads uploaded from spreadsheets.'],
            'referral' => ['Referral', LeadChannel::Referral, SourceDriver::PartnerApiV1, 'Customer and partner referrals.'],
            LeadSource::Direct => ['Phone, walk-in and events', LeadChannel::Phone, SourceDriver::ManualEntry, 'Leads the team enters by hand from calls, visits, referrals and events.'],
        ];

        foreach ($sources as $code => [$name, $channel, $driver, $description]) {
            LeadSource::query()->firstOrCreate(['code' => $code], [
                'name' => $name,
                'channel' => $channel,
                'driver' => $driver,
                'is_active' => true,
                'distribute_to_lms' => true,
                'description' => $description,
            ]);
        }
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'organization', 50, '');
        $slug = in_array($base, self::ReservedSlugs, true) ? $base.'-org' : $base;
        $suffix = 2;

        while (Organization::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
