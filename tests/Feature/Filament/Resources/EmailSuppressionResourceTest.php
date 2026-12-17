<?php

use App\Enums\CampaignStatus;
use App\Enums\EmailFeedbackType;
use App\Enums\MarketingMessageStatus;
use App\Enums\Plan;
use App\Enums\SuppressionReason;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Campaigns\Pages\ViewCampaign;
use App\Filament\Resources\Campaigns\RelationManagers\MessagesRelationManager;
use App\Filament\Resources\EmailSuppressions\Pages\ListEmailSuppressions;
use App\Models\Campaign;
use App\Models\EmailSuppression;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
});

it('lists suppressed addresses masked, and finds one by its full address', function () {
    $asha = EmailSuppression::factory()->forEmail('asha@example.com')->create(['reason' => SuppressionReason::Complaint, 'detail' => 'Marked as spam in Gmail']);
    $ravi = EmailSuppression::factory()->forEmail('ravi@example.com')->create(['source' => 'manual', 'detail' => 'Asked by phone']);
    $lifted = EmailSuppression::factory()->forEmail('meera@example.com')->create(['lifted_at' => now(), 'lifted_by_user_id' => $this->manager->id, 'lift_note' => 'Mailbox fixed']);
    $erased = EmailSuppression::factory()->create(['masked_email' => null]);

    Livewire::actingAs($this->manager)
        ->test(ListEmailSuppressions::class)
        ->assertCanSeeTableRecords([$asha, $ravi, $erased])
        ->assertCanNotSeeTableRecords([$lifted])
        ->assertSee(['a***@example.com', 'From a bounce file: Marked as spam in Gmail', 'No marketing; enquiry emails still go', 'Added by hand: Asked by phone', 'No emails at all', 'Erased on request'])
        ->assertDontSee('asha@example.com')
        ->assertTableColumnHasDescription('reason', 'No marketing; enquiry emails still go', $asha)
        ->assertTableColumnHasDescription('reason', 'No emails at all', $ravi)
        ->assertActionVisible(TestAction::make('lift')->table($asha))
        ->filterTable('address', ['email' => 'Asha@Example.com'])
        ->assertCanSeeTableRecords([$asha])
        ->assertCanNotSeeTableRecords([$ravi, $erased])
        ->resetTableFilters()
        ->filterTable('active', false)
        ->assertCanSeeTableRecords([$lifted])
        ->assertSee($this->manager->name.': Mailbox fixed')
        ->assertActionHidden(TestAction::make('lift')->table($lifted));
});

it('stops emailing an address by hand, once', function () {
    $page = fn () => Livewire::actingAs($this->manager)->test(ListEmailSuppressions::class);

    $page()->callAction('suppress', ['email' => 'not-an-address'])->assertHasActionErrors(['email' => 'email']);
    $page()->callAction('suppress', ['email' => 'Meera@example.com', 'note' => 'Asked by phone'])->assertHasNoActionErrors()->assertNotified('The address will not be emailed');
    $page()->callAction('suppress', ['email' => 'meera@example.com'])->assertNotified('Not saved');

    expect(EmailSuppression::query()->sole())
        ->masked_email->toBe('m***@example.com')
        ->reason->toBe(SuppressionReason::Manual)
        ->created_by_user_id->toBe($this->manager->id);
});

it('reads a bounce file and removes the upload', function () {
    Storage::fake('local');
    $file = UploadedFile::fake()->createWithContent('bounces.csv', "Email,Type,Date\npriya@example.com,bounce,2026-12-10\nravi@example.com,opened,2026-12-10\n");

    Livewire::actingAs($this->manager)
        ->test(ListEmailSuppressions::class)
        ->callAction('import', data: ['file' => $file])
        ->assertHasNoActionErrors()
        ->assertNotified('1 reports read, 1 addresses suppressed');

    expect(EmailSuppression::query()->sole()->masked_email)->toBe('p***@example.com')
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('emails an address again only with a reason', function () {
    $suppression = EmailSuppression::factory()->forEmail('asha@example.com')->create(['reason' => SuppressionReason::Complaint]);

    Livewire::actingAs($this->manager)
        ->test(ListEmailSuppressions::class)
        ->mountAction(TestAction::make('lift')->table($suppression))
        ->assertMountedActionModalSee('This person marked one of your emails as spam')
        ->callMountedAction()
        ->assertHasActionErrors(['note' => 'required']);

    Livewire::actingAs($this->manager)
        ->test(ListEmailSuppressions::class)
        ->callAction(TestAction::make('lift')->table($suppression), ['note' => 'Asked on the phone to get offers again'])
        ->assertHasNoActionErrors()
        ->assertNotified('The address will be emailed again');

    expect($suppression->fresh())->isActive()->toBeFalse()->lift_note->toBe('Asked on the phone to get offers again');
});

it('lets analysts see the list but not change it', function () {
    $suppression = EmailSuppression::factory()->create();

    Livewire::actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->test(ListEmailSuppressions::class)
        ->assertCanSeeTableRecords([$suppression])
        ->assertActionHidden('suppress')
        ->assertActionHidden('import')
        ->assertActionHidden(TestAction::make('lift')->table($suppression));
});

it('leaves emailing an address again to members who see every client', function () {
    $suppression = EmailSuppression::factory()->create();
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    TenantContext::restrictToWorkspaces([]);

    Livewire::actingAs($member)
        ->test(ListEmailSuppressions::class)
        ->assertActionVisible('suppress')
        ->assertActionHidden(TestAction::make('lift')->table($suppression));
});

it('is closed to organizations whose plan has no marketing automation', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs(User::factory()->role(UserRole::Owner)->create())
        ->get(route('filament.admin.resources.email-suppressions.index'))
        ->assertForbidden();
});

it('shows which campaign emails bounced or were marked as spam', function () {
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Sent]);
    $lead = Lead::factory()->create();
    $message = MarketingMessage::query()->create(['workspace_id' => $campaign->workspace_id, 'campaign_id' => $campaign->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'channel' => 'email', 'purpose' => 'marketing', 'status' => MarketingMessageStatus::Sent, 'sent_at' => now()]);
    $message->forceFill(['feedback' => EmailFeedbackType::Complaint, 'feedback_at' => now()])->save();

    Livewire::actingAs($this->manager)
        ->test(MessagesRelationManager::class, ['ownerRecord' => $campaign, 'pageClass' => ViewCampaign::class])
        ->assertTableColumnStateSet('feedback', EmailFeedbackType::Complaint, $message)
        ->assertSee('Marked as spam')
        ->filterTable('feedback', EmailFeedbackType::HardBounce->value)
        ->assertCanNotSeeTableRecords([$message]);
});
