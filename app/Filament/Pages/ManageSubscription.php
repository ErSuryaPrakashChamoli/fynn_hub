<?php

namespace App\Filament\Pages;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use App\Filament\Support\DomainRules;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Payments\SubscriptionCheckout;
use App\Services\Platform\Entitlements;
use App\Services\Platform\SubscriptionManager;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Number;
use UnitEnum;

/**
 * The organization's own subscription, for its owners: where it stands,
 * what the plan allows and how much is used, and the changes they can
 * make. They pay online once the platform has set that up. A smaller plan
 * and an end take effect when the paid period ends; a larger plan is paid
 * for online or asked of the platform.
 */
class ManageSubscription extends Page
{
    protected string $view = 'filament.pages.manage-subscription';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Subscription';

    protected static ?string $slug = 'subscription';

    private ?string $payUrl = null;

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ManageOrganization->value);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pay')
                ->label('Pay online')
                ->icon(Heroicon::OutlinedCreditCard)
                ->visible(fn (): bool => $this->payUrl() !== null)
                ->url(fn (): ?string => $this->payUrl()),
            Action::make('changePlan')
                ->label('Change plan')
                ->schema([
                    Select::make('plan')
                        ->options(fn (): array => collect(Plan::cases())->reject(fn (Plan $plan): bool => $plan === Plan::Trial)->mapWithKeys(fn (Plan $plan): array => [$plan->value => $plan->getLabel()])->all())
                        ->required()
                        ->helperText(fn (): string => 'A smaller plan starts when the paid period renews. For a larger one '.($this->payUrl() === null ? '' : 'use Pay online, or ask here: ').'the platform team is told and contacts you.'),
                ])
                ->action(fn (array $data) => $this->changePlan(Plan::from($data['plan']))),
            Action::make('keepPlan')
                ->label('Keep the current plan')
                ->color('gray')
                ->visible(fn (): bool => $this->subscription()->next_plan !== null && $this->subscription()->next_plan_at === null)
                ->requiresConfirmation()
                ->action(fn () => $this->attempt(fn (SubscriptionManager $manager) => $manager->keepPlan($this->organization(), $this->user()), 'The plan stays as it is')),
            Action::make('cancel')
                ->label('End subscription')
                ->color('danger')
                ->visible(fn (): bool => $this->subscription()->status === SubscriptionStatus::Active && ! $this->subscription()->isManaged() && ! $this->subscription()->cancel_at_period_end)
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'FLI keeps working until '.$this->date($this->subscription()->current_period_end).'. After that the organization is suspended and its data is kept.')
                ->schema([Textarea::make('reason')->label('Why are you leaving?')->maxLength(500)])
                ->action(fn (array $data) => $this->attempt(fn (SubscriptionManager $manager) => $manager->cancelAtPeriodEnd($this->organization(), $data['reason'] ?? null, $this->user()), 'The subscription will end with the paid period')),
            Action::make('resume')
                ->label('Keep the subscription')
                ->visible(fn (): bool => $this->subscription()->cancel_at_period_end)
                ->requiresConfirmation()
                ->action(fn () => $this->attempt(fn (SubscriptionManager $manager) => $manager->resume($this->organization(), $this->user()), 'The subscription continues')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $organization = $this->organization();
        $subscription = $this->subscription();
        $entitlements = app(Entitlements::class);
        $plan = $organization->plan;

        return [
            'plan' => $plan,
            'status' => $subscription->status,
            'facts' => array_filter([
                'Trial ends' => $subscription->status === SubscriptionStatus::Trialing ? $this->date($organization->trial_ends_at) : null,
                'Paid' => $subscription->billing_interval?->getLabel(),
                $subscription->cancel_at_period_end ? 'Ends' : 'Renews' => $this->date($subscription->current_period_end),
                $subscription->next_plan_at === null ? 'Plan from then' : 'Plan from '.$this->date($subscription->next_plan_at) => $subscription->next_plan?->getLabel(),
            ]),
            'isManaged' => $subscription->isManaged(),
            'usage' => [
                'Members and open invitations' => [$entitlements->seatsUsed($organization), $plan->limit('seats')],
                'Active workspaces' => [$entitlements->workspacesUsed($organization), $plan->limit('workspaces')],
                'Leads this month' => [$entitlements->leadsThisMonth($organization), $plan->limit('leads_per_month')],
                'AI drafts this month' => [app(AiAssistant::class)->usedThisMonth($organization), $plan->limit('ai_drafts_per_month')],
            ],
            'payments' => SubscriptionPayment::query()
                ->where('organization_id', $organization->getKey())
                ->whereNotNull('paid_at')
                ->with('invoice')
                ->latest('paid_at')
                ->limit(24)
                ->get()
                ->map(fn (SubscriptionPayment $payment): array => [
                    'paid' => $this->date($payment->paid_at),
                    'what' => $payment->plan->getLabel().', '.mb_strtolower($payment->billing_interval->getLabel()),
                    'period' => $payment->period_end === null ? null : $this->date($payment->period_start).' to '.$this->date($payment->period_end),
                    'amount' => Number::currency((float) $payment->amount, $payment->currency, 'en_IN'),
                    'status' => $payment->status,
                    'invoice' => $payment->invoice?->number,
                    'invoice_url' => $payment->invoice === null ? null : URL::temporarySignedRoute('subscription.invoice', now()->addDay(), ['reference' => $payment->reference]),
                ])
                ->all(),
            'plans' => Plan::cases(),
            'features' => Feature::cases(),
        ];
    }

    private function changePlan(Plan $plan): void
    {
        $subscription = $this->subscription();
        $startsAtRenewal = $subscription->status === SubscriptionStatus::Active && ! $subscription->isManaged() && $plan->isSmallerThan($this->organization()->plan);

        $startsAtRenewal
            ? $this->attempt(fn (SubscriptionManager $manager) => $manager->scheduleDowngrade($this->organization(), $plan, $this->user()), "The {$plan->getLabel()} plan starts at the renewal")
            : $this->attempt(fn (SubscriptionManager $manager) => $manager->requestPlan($this->organization(), $plan, $this->user()), 'The platform team has been told');
    }

    private function attempt(\Closure $change, string $done): void
    {
        abort_unless(self::canAccess(), 403);
        DomainRules::attempt(fn () => $change(app(SubscriptionManager::class)), 'Not changed');
        Notification::make()->title($done)->success()->send();
    }

    private function payUrl(): ?string
    {
        return $this->payUrl ??= app(SubscriptionCheckout::class)->payUrl($this->organization());
    }

    private function organization(): Organization
    {
        return TenantContext::organization();
    }

    private function subscription(): Subscription
    {
        return app(SubscriptionManager::class)->for($this->organization());
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }

    private function date(?\DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : CarbonImmutable::instance($moment)->setTimezone(TenantContext::timezone())->format('d M Y');
    }
}
