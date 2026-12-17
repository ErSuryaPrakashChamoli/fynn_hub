<?php

use App\Enums\ConsentChannel;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessagePurpose;
use App\Enums\SkipReason;
use App\Enums\WorkflowRunStatus;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\Organization;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Models\Workspace;
use App\Services\Consent\ConsentLedger;
use App\Services\Marketing\LinkTracker;
use App\Services\Reports\MarketingReport;
use App\Services\Reports\ReportFilters;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

/**
 * @param  array<string, mixed>  $attributes
 */
function reportMessage(array $attributes): MarketingMessage
{
    $lead = Lead::factory()->create(isset($attributes['workspace_id']) ? ['workspace_id' => $attributes['workspace_id']] : []);

    return MarketingMessage::query()->create([
        'workspace_id' => $lead->workspace_id,
        'contact_id' => $lead->contact_id,
        'lead_id' => $lead->id,
        'channel' => 'email',
        'purpose' => MessagePurpose::Marketing,
        'status' => MarketingMessageStatus::Sent,
        'sent_at' => now(),
        ...$attributes,
    ]);
}

it('counts the messages prepared in the period by where they stand, with clicks and unsubscribes per campaign', function () {
    $campaign = Campaign::factory()->create(['name' => 'Diwali offer']);
    $in = ['campaign_id' => $campaign->id, 'workspace_id' => $campaign->workspace_id];
    $sent = reportMessage($in);
    reportMessage($in);
    reportMessage([...$in, 'status' => MarketingMessageStatus::Skipped, 'skip_reason' => SkipReason::NoConsent, 'sent_at' => null]);
    reportMessage([...$in, 'status' => MarketingMessageStatus::Failed, 'sent_at' => null]);
    reportMessage([...$in, 'status' => MarketingMessageStatus::Queued, 'sent_at' => null]);
    reportMessage([...$in, 'purpose' => MessagePurpose::Service]);
    $this->travel(-40)->days();
    $old = reportMessage($in);
    app(ConsentLedger::class)->recordUnsubscribe($old);
    app(LinkTracker::class)->record($old, 'https://fynnedge.example/offer');
    $this->travelBack();
    app(ConsentLedger::class)->recordUnsubscribe($sent);
    app(LinkTracker::class)->record($sent, 'https://fynnedge.example/offer');
    app(LinkTracker::class)->record($sent, 'https://fynnedge.example/apply');
    $report = app(MarketingReport::class);
    $filters = ReportFilters::fromArray([]);

    expect($report->totals($filters))->toBe([
        'prepared' => 6, 'sent' => 3, 'waiting' => 1, 'skipped' => 1, 'failed' => 1,
        'marketing_sent' => 2, 'clicked' => 1, 'click_rate' => 50.0, 'unsubscribes' => 1, 'unsubscribe_rate' => 50.0,
    ])
        ->and($report->skipReasons($filters))->toBe(['No marketing consent' => 1])
        ->and($report->campaigns($filters)->sole())->toMatchArray(['name' => 'Diwali offer', 'channel' => 'Email', 'prepared' => 6, 'sent' => 3, 'clicked' => 1, 'unsubscribes' => 1]);
});

it('counts a stop reply to a WhatsApp message as an unsubscribe from its campaign', function () {
    $campaign = Campaign::factory()->create(['name' => 'June WhatsApp offer', 'channel' => 'whatsapp']);
    $in = ['campaign_id' => $campaign->id, 'workspace_id' => $campaign->workspace_id, 'channel' => 'whatsapp'];
    $stopped = reportMessage($in);
    reportMessage($in);
    app(ConsentLedger::class)->recordChannelOptOut($stopped->contact, $stopped->lead_id, ConsentChannel::WhatsApp, 'replied "STOP" on WhatsApp', ['marketing_message_id' => $stopped->id]);
    $filters = ReportFilters::fromArray([]);

    expect(app(MarketingReport::class)->totals($filters))->toMatchArray(['unsubscribes' => 1, 'unsubscribe_rate' => 50.0])
        ->and(app(MarketingReport::class)->campaigns($filters)->sole())->toMatchArray(['name' => 'June WhatsApp offer', 'unsubscribes' => 1]);
});

it('shows each workflow\'s runs started in the period by where they stand, and its messages', function () {
    $workflow = Workflow::factory()->active()->create(['name' => 'Welcome']);
    $run = fn (WorkflowRunStatus $status, int $daysAgo = 0): WorkflowRun => WorkflowRun::query()->create(['workspace_id' => $workflow->workspace_id, 'workflow_id' => $workflow->id, 'lead_id' => Lead::factory()->create()->id, 'status' => $status, 'step' => 1, 'started_at' => now()->subDays($daysAgo)]);
    $active = $run(WorkflowRunStatus::Active);
    $run(WorkflowRunStatus::Completed);
    $run(WorkflowRunStatus::Exited);
    $run(WorkflowRunStatus::Exited, 45);
    $message = reportMessage(['workspace_id' => $workflow->workspace_id, 'workflow_run_id' => $active->id, 'workflow_step' => 0]);
    reportMessage(['workspace_id' => $workflow->workspace_id, 'workflow_run_id' => $active->id, 'workflow_step' => 2, 'status' => MarketingMessageStatus::Skipped, 'skip_reason' => SkipReason::FrequencyCap, 'sent_at' => null]);
    app(ConsentLedger::class)->recordUnsubscribe($message);
    app(LinkTracker::class)->record($message, 'https://fynnedge.example/offer');

    expect(app(MarketingReport::class)->workflows(ReportFilters::fromArray([]))->sole())->toBe([
        'id' => $workflow->id, 'name' => 'Welcome', 'started' => 3, 'active' => 1, 'completed' => 1, 'exited' => 1, 'stopped' => 0, 'sent' => 1, 'skipped' => 1, 'clicked' => 1, 'unsubscribes' => 1,
    ]);
});

it('covers one client when asked, and only the clients a member can see', function () {
    $other = Workspace::factory()->create();
    $links = app(LinkTracker::class);
    $links->record(reportMessage([]), 'https://fynnedge.example/offer');
    $links->record(reportMessage(['workspace_id' => $other->id]), 'https://fynnedge.example/offer');
    $links->record(TenantContext::run(Organization::factory()->create(), fn (): MarketingMessage => reportMessage([])), 'https://fynnedge.example/offer');
    $report = app(MarketingReport::class);
    $filters = ReportFilters::fromArray([]);

    expect($report->totals($filters))->toMatchArray(['sent' => 2, 'clicked' => 2])
        ->and($report->totals($filters, $other->id))->toMatchArray(['sent' => 1, 'marketing_sent' => 1, 'clicked' => 1]);

    TenantContext::restrictToWorkspaces([$other->id]);

    expect($report->totals($filters))->toMatchArray(['sent' => 1, 'clicked' => 1]);
});
