<?php

use App\Enums\LeadChannel;
use App\Enums\Plan;
use App\Enums\ReportDimension;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\AskReports;
use App\Filament\Resources\CustomReports\CustomReportResource;
use App\Models\CustomReport;
use App\Models\Lead;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiReply;
use App\Services\Platform\UsageMeter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00', 'Asia/Kolkata'));
    $this->analyst = User::factory()->role(UserRole::Analyst)->create();
    $this->platformAnswer = new AiReply(json_encode([
        'answerable' => true, 'why_not' => '', 'dimension' => 'platform', 'second_dimension' => null, 'metrics' => ['leads'],
        'source_id' => null, 'product_id' => null, 'client_id' => null, 'campaign_id' => null, 'platform' => null, 'team' => null,
        'start_date' => '2026-12-01', 'end_date' => '2026-12-14',
    ]), 'claude-opus-5-5', 1200, 90);
});

it('shows how the question was read, with figures FLI worked out, and saves it as a custom report', function () {
    aiAnswers($this->platformAnswer);
    switchOnAiAnalysis();
    Lead::factory()->count(3)->create(['channel' => LeadChannel::Facebook]);
    Lead::factory()->create(['channel' => LeadChannel::Facebook, 'received_at' => '2026-11-20 06:00:00']);
    CustomReport::factory()->create(['name' => 'Taken']);

    $page = Livewire::actingAs($this->analyst)->test(AskReports::class)
        ->assertActionHidden('saveReport')
        ->fillForm(['question' => 'Where did December leads come from?'])
        ->call('ask')
        ->assertHasNoFormErrors()
        ->assertSee('Where did December leads come from?')
        ->assertSeeInOrder(['Grouped by', 'Platform', 'Shows', 'Leads', '01 Dec 2026', '14 Dec 2026', 'All leads', 'not by the AI', 'Facebook Lead Ads', '3', 'Total', '3'])
        ->callAction('saveReport', data: ['name' => ' Taken '])
        ->assertHasFormErrors(['name']);

    $page->fillForm(['name' => ' December platforms '])->callMountedAction();
    $report = CustomReport::query()->where('name', 'December platforms')->sole();

    $page->assertRedirect(CustomReportResource::getUrl('view', ['record' => $report, 'startDate' => '2026-12-01', 'endDate' => '2026-12-14']));
    expect($report)->dimension->toBe(ReportDimension::Platform)->metrics->toBe(['leads'])->filters->toBe([])->created_by_user_id->toBe($this->analyst->id);
});

it('says under the question why there is no answer, and takes the last one away', function () {
    aiAnswers($this->platformAnswer, new AiReply(json_encode(['answerable' => false, 'why_not' => 'Reports do not show costs.']), 'claude-opus-5-5', 900, 40));
    switchOnAiAnalysis();

    Livewire::actingAs($this->analyst)->test(AskReports::class)
        ->fillForm(['question' => 'Where did leads come from?'])
        ->call('ask')
        ->assertSee('How your question was read')
        ->fillForm(['question' => 'What did a lead cost?'])
        ->call('ask')
        ->assertHasErrors(['data.question' => 'A report cannot answer this. Reports do not show costs.'])
        ->assertDontSee('How your question was read')
        ->fillForm(['question' => ''])
        ->call('ask')
        ->assertHasFormErrors(['question']);
});

it('offers the AI only the clients the member sees, and counts only their leads', function () {
    $ai = aiAnswers($this->platformAnswer);
    switchOnAiAnalysis();
    $mine = Workspace::factory()->create(['name' => 'My client']);
    $other = Workspace::factory()->create(['name' => 'Their client']);
    Lead::factory()->create(['workspace_id' => $mine->id, 'channel' => LeadChannel::Facebook]);
    Lead::factory()->count(6)->create(['workspace_id' => $other->id, 'channel' => LeadChannel::Website]);
    $member = User::factory()->role(UserRole::Analyst, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$mine->id]);
    $this->actingAs($member)->get(AskReports::getUrl())->assertOk();

    Livewire::test(AskReports::class)
        ->fillForm(['question' => 'Where did leads come from?'])
        ->call('ask')
        ->assertSee('Facebook Lead Ads')
        ->assertDontSee('FynnEdge Website');

    expect($ai->prompts[0]->input)->toContain('My client')->not->toContain('Their client');
});

it('does not let the browser change the settings of an answer', function () {
    aiAnswers();
    switchOnAiAnalysis();

    Livewire::actingAs($this->analyst)->test(AskReports::class)->set('settings', ['dimension' => 'employee']);
})->throws(CannotUpdateLockedPropertyException::class);

it('is there for staff who see reports, once an owner has switched AI analysis on', function () {
    $open = fn (User $user) => $this->actingAs($user)->get(AskReports::getUrl());
    aiAnswers();
    switchOnAiDrafting();

    $open($this->analyst)->assertForbidden();

    switchOnAiAnalysis();

    $open($this->analyst)->assertOk();
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([Workspace::factory()->create()->id]);
    $open($client)->assertForbidden();

    $this->organization->fresh()->update(['plan' => Plan::Business]);
    app(UsageMeter::class)->increment(AiAssistant::UsageMetric, 300, $this->organization->id);

    $open($this->analyst)->assertOk();
    Livewire::actingAs($this->analyst)->test(AskReports::class)->fillForm(['question' => 'How many leads?'])->call('ask')->assertHasErrors(['data.question' => 'This month\'s 300 AI drafts have been used.']);
});
