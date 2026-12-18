<?php

namespace App\Filament\Support;

use App\Enums\Permission;
use App\Enums\SubscriptionStatus;
use App\Services\Platform\SubscriptionManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * What an organization's owners are told at the top of every page while
 * their trial is about to end or their subscription is unpaid or ending.
 */
class SubscriptionBanner
{
    public function __construct(private SubscriptionManager $subscriptions) {}

    public function render(): string
    {
        $message = $this->message();

        return $message === null ? '' : view('filament.subscription-banner', ['message' => $message])->render();
    }

    public function message(): ?string
    {
        $organization = TenantContext::organization();

        if ($organization === null || Gate::denies(Permission::ManageOrganization->value)) {
            return null;
        }

        $subscription = $this->subscriptions->for($organization);
        $ends = $this->subscriptions->stageEnds($organization, $subscription);

        if ($ends === null) {
            return null;
        }

        $isNear = $ends->lte(CarbonImmutable::now()->addDays((int) max([0, ...(array) config('fynnhub.subscriptions.remind_days_before')])));
        $on = $ends->setTimezone($organization->timezone)->format('d M Y');

        return match (true) {
            $subscription->status === SubscriptionStatus::PastDue => "Your subscription payment is due. Everything keeps working until {$on}.",
            $subscription->status === SubscriptionStatus::Grace => "Your subscription is unpaid. No members or workspaces can be added, and the organization is suspended on {$on} unless a plan is paid for.",
            $subscription->status === SubscriptionStatus::Trialing && $isNear => "Your trial ends on {$on}. Choose a plan to keep using FLI without a break.",
            $subscription->cancel_at_period_end && $isNear => "Your subscription ends on {$on}.",
            default => null,
        };
    }
}
