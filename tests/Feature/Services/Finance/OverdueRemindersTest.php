<?php

use App\Enums\InvoiceStatus;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\ClientContact;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\InvoiceReminder;
use App\Services\Finance\OverdueReminders;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 11:00', 'Asia/Kolkata'));
    $this->workspace = Workspace::factory()->create();
    $this->clientUser = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $this->clientUser->id)->sole()->workspaces()->sync([$this->workspace->id]);
    ClientContact::factory()->create(['workspace_id' => $this->workspace->id, 'is_primary' => true, 'email' => 'Accounts@client.test']);
    ClientContact::factory()->create(['workspace_id' => $this->workspace->id, 'is_primary' => false, 'email' => 'marketing@client.test']);
    $this->reminders = app(OverdueReminders::class);
});

/**
 * An issued, unpaid invoice of the given client, due on the given day.
 *
 * @param  array<string, mixed>  $attributes
 */
function overdueInvoice(string $due, ?Workspace $workspace = null, array $attributes = []): Invoice
{
    return Invoice::factory()->create([
        'workspace_id' => ($workspace ?? test()->workspace)->id,
        'status' => InvoiceStatus::Issued,
        'number' => 'FE/26-27/'.fake()->unique()->numerify('####'),
        'issue_date' => '2026-11-01',
        'due_date' => $due,
        'subtotal' => 10000,
        'total' => 10000,
        ...$attributes,
    ]);
}

function turnRemindersOn(?Organization $organization = null): void
{
    $organization ??= test()->organization;
    $organization->forceFill(['settings' => [...$organization->settings ?? [], 'billing' => ['overdue_reminders' => true, 'payment_instructions' => 'UPI fynnedge@hdfc']]])->save();
}

it('sends nothing until the organization turns reminders on', function () {
    overdueInvoice('2026-12-09');

    expect($this->reminders->run())->toBe(0);
    Notification::assertNothingSent();
});

it('reminds the client\'s portal users and primary contact the day after the due date, then at each step', function () {
    turnRemindersOn();
    $invoice = overdueInvoice('2026-12-09');

    expect($this->reminders->run())->toBe(1)
        ->and($this->reminders->run())->toBe(0);

    Notification::assertSentToTimes($this->clientUser, InvoiceReminder::class, 1);
    Notification::assertSentOnDemandTimes(InvoiceReminder::class, 1);
    Notification::assertSentOnDemand(InvoiceReminder::class, fn (InvoiceReminder $reminder, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'accounts@client.test' && $reminder->url === null);
    expect($invoice->fresh())->reminders_sent->toBe(1)->last_reminded_at->not->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-12-16 11:00', 'Asia/Kolkata'));
    expect($this->reminders->run())->toBe(1)
        ->and($invoice->fresh()->reminders_sent)->toBe(2);
});

it('sends one reminder for the latest step after missed days, and none for invoices paid, not yet due or with nobody to remind', function () {
    turnRemindersOn();
    $late = overdueInvoice('2026-11-20');
    $paid = overdueInvoice('2026-11-20', attributes: ['status' => InvoiceStatus::Paid, 'amount_paid' => 10000]);
    $notDue = overdueInvoice('2026-12-15');
    $nobody = overdueInvoice('2026-11-20', Workspace::factory()->create());

    expect($this->reminders->run())->toBe(1)
        ->and($late->fresh()->reminders_sent)->toBe(3)
        ->and([$paid->fresh()->reminders_sent, $notDue->fresh()->reminders_sent, $nobody->fresh()->reminders_sent])->toBe([0, 0, 0]);
    Notification::assertSentToTimes($this->clientUser, InvoiceReminder::class, 1);
});

it('reminds from the daily command only for organizations whose plan includes invoicing', function () {
    turnRemindersOn();
    $invoice = overdueInvoice('2026-12-09');
    $business = Organization::factory()->plan(Plan::Business)->create();
    turnRemindersOn($business);
    $theirs = TenantContext::run($business, function (): Invoice {
        $workspace = Workspace::factory()->create();
        ClientContact::factory()->create(['workspace_id' => $workspace->id, 'is_primary' => true, 'email' => 'owner@business.test']);

        return overdueInvoice('2026-12-09', $workspace);
    });

    $this->artisan('fynnhub:invoice-reminders')->assertSuccessful();

    expect($invoice->fresh()->reminders_sent)->toBe(1)
        ->and(TenantContext::run($business, fn () => $theirs->fresh()->reminders_sent))->toBe(0);
});
