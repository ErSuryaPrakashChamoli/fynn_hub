<?php

use App\Enums\ChargeFrequency;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\ApiClient;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\ClientReport;
use App\Models\Expense;
use App\Models\InboundMessage;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\MetaConnection;
use App\Models\MetaLeadForm;
use App\Models\OutboundDelivery;
use App\Models\Proposal;
use App\Models\ReconciliationRun;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Models\Workflow;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

dataset('panel pages', [
    'leads' => ['filament.admin.resources.leads.index', Permission::ViewLeads],
    'deliveries' => ['filament.admin.resources.outbound-deliveries.index', Permission::ViewDeliveries],
    'inbox' => ['filament.admin.resources.inbound-messages.index', Permission::ViewInboundMessages],
    'api clients' => ['filament.admin.resources.api-clients.index', Permission::ManageApiClients],
    'meta connections' => ['filament.admin.resources.meta-connections.index', Permission::ManageIntegrations],
    'meta lead forms' => ['filament.admin.resources.meta-lead-forms.index', Permission::ManageIntegrations],
    'ad platform accounts' => ['filament.admin.resources.ad-platform-connections.index', Permission::ManageIntegrations],
    'alerts' => ['filament.admin.resources.alerts.index', Permission::ViewMonitoring],
    'reconciliation' => ['filament.admin.resources.reconciliation-runs.index', Permission::ViewMonitoring],
    'lead sources' => ['filament.admin.resources.lead-sources.index', Permission::ManageSources],
    'loan products' => ['filament.admin.resources.loan-products.index', Permission::ManageProducts],
    'lms status mappings' => ['filament.admin.resources.lms-status-mappings.index', Permission::ManageStatusMappings],
    'users' => ['filament.admin.resources.users.index', Permission::ManageUsers],
    'departments' => ['filament.admin.resources.departments.index', Permission::ManageUsers],
    'audit log' => ['filament.admin.resources.audit-logs.index', Permission::ViewAuditLog],
    'integration monitoring' => ['filament.admin.pages.integration-monitoring', Permission::ViewMonitoring],
    'reports' => ['filament.admin.pages.reports', Permission::ViewReports],
    'client portal' => ['filament.admin.pages.portal', Permission::UseClientPortal],
    'service catalogue' => ['filament.admin.resources.services.index', Permission::ManageServices],
    'service agreements' => ['filament.admin.resources.service-agreements.index', Permission::ViewDelivery],
    'delivery dashboard' => ['filament.admin.pages.delivery-dashboard', Permission::ViewDelivery],
    'asset collections' => ['filament.admin.resources.asset-collections.index', Permission::ViewContent],
    'social accounts' => ['filament.admin.resources.social-accounts.index', Permission::ViewContent],
    'publishing' => ['filament.admin.resources.publications.index', Permission::ViewContent],
    'ad accounts' => ['filament.admin.resources.ad-accounts.index', Permission::ViewMarketing],
    'spend imports' => ['filament.admin.resources.ad-spend-imports.index', Permission::ViewMarketing],
    'cost per lead' => ['filament.admin.pages.cost-per-lead', Permission::ViewMarketing],
    'seo' => ['filament.admin.resources.seo-projects.index', Permission::ViewMarketing],
    'websites' => ['filament.admin.resources.websites.index', Permission::ViewMarketing],
    'website analytics' => ['filament.admin.pages.website-analytics', Permission::ViewMarketing],
    'campaign links' => ['filament.admin.resources.utm-links.index', Permission::ViewMarketing],
    'campaigns' => ['filament.admin.resources.campaigns.index', Permission::ViewMarketing],
    'message templates' => ['filament.admin.resources.message-templates.index', Permission::ViewMarketing],
    'audiences' => ['filament.admin.resources.audience-segments.index', Permission::ViewMarketing],
    'workflows' => ['filament.admin.resources.workflows.index', Permission::ViewMarketing],
    'metric definitions' => ['filament.admin.pages.metric-definitions', Permission::ViewReports],
    'scheduled reports' => ['filament.admin.resources.report-schedules.index', [Permission::ExportReports, Permission::ViewClients]],
    'clients overview' => ['filament.admin.pages.clients-overview', Permission::ViewReports],
    'agency overview' => ['filament.admin.pages.agency-overview', [Permission::ViewReports, Permission::ViewClients]],
    'lead routing' => ['filament.admin.pages.lead-routing', Permission::ViewDeliveries],
    'campaigns and workflows' => ['filament.admin.pages.marketing-performance', Permission::ViewMarketing],
    'billing settings' => ['filament.admin.pages.billing-settings', Permission::ManageFinance],
    'proposals' => ['filament.admin.resources.proposals.index', Permission::ManageProspects],
    'expenses' => ['filament.admin.resources.expenses.index', Permission::ViewFinance],
    'team costs' => ['filament.admin.pages.team-costs', Permission::ManageFinance],
    'profitability' => ['filament.admin.pages.profitability', Permission::ViewFinance],
    'utilisation' => ['filament.admin.pages.utilisation', Permission::ViewFinance],
    'subscription' => ['filament.admin.pages.subscription', Permission::ManageOrganization],
    'getting started' => ['filament.admin.pages.getting-started', Permission::ManageOrganization],
]);

it('opens a page only for roles granted its permissions', function (string $route, Permission|array $permissions) {
    $roles = array_filter(UserRole::cases(), fn (UserRole $role): bool => $role->canAccessPanel());
    $required = is_array($permissions) ? $permissions : [$permissions];

    foreach ($roles as $role) {
        $user = User::factory()->role($role)->create();
        $granted = collect($required)->every(fn (Permission $permission): bool => $role->grants($permission));

        $this->actingAs($user)
            ->get(route($route))
            ->assertStatus($granted ? 200 : 403);
    }
})->with('panel pages');

it('denies every page to a deactivated Super Admin', function () {
    $user = User::factory()->admin()->inactive()->create();

    $this->actingAs($user)->get(route('filament.admin.resources.leads.index'))->assertForbidden();
});

it('renders every record page for a Super Admin', function () {
    $admin = User::factory()->admin()->create();
    $lead = Lead::factory()->create();
    $delivery = OutboundDelivery::factory()->for($lead)->create();
    $source = LeadSource::factory()->create();
    $form = MetaLeadForm::factory()->create();
    $campaign = Campaign::factory()->create();
    $workflow = Workflow::factory()->create(['steps' => [['type' => 'send', 'message_template_id' => $campaign->message_template_id]]]);

    $urls = [
        route('filament.admin.pages.dashboard'),
        route('filament.admin.resources.leads.view', ['record' => $lead]),
        route('filament.admin.resources.outbound-deliveries.view', ['record' => $delivery]),
        route('filament.admin.resources.inbound-messages.view', ['record' => InboundMessage::factory()->create()]),
        route('filament.admin.resources.alerts.view', ['record' => Alert::factory()->create()]),
        route('filament.admin.resources.api-clients.view', ['record' => ApiClient::factory()->create()]),
        route('filament.admin.resources.api-clients.edit', ['record' => ApiClient::factory()->create()]),
        route('filament.admin.resources.meta-connections.view', ['record' => MetaConnection::factory()->create()]),
        route('filament.admin.resources.meta-connections.edit', ['record' => MetaConnection::factory()->create()]),
        route('filament.admin.resources.meta-connections.create'),
        route('filament.admin.resources.meta-lead-forms.view', ['record' => $form]),
        route('filament.admin.resources.meta-lead-forms.edit', ['record' => $form]),
        route('filament.admin.resources.reconciliation-runs.view', ['record' => ReconciliationRun::query()->create(['status' => 'completed', 'started_at' => now()])]),
        route('filament.admin.resources.audit-logs.view', ['record' => AuditLog::factory()->create()]),
        route('filament.admin.resources.users.view', ['record' => $admin]),
        route('filament.admin.resources.users.edit', ['record' => $admin]),
        route('filament.admin.resources.users.create'),
        route('filament.admin.resources.lead-sources.view', ['record' => $source]),
        route('filament.admin.resources.lead-sources.edit', ['record' => $source]),
        route('filament.admin.resources.loan-products.edit', ['record' => LoanProduct::factory()->create()]),
        route('filament.admin.resources.campaigns.view', ['record' => $campaign]),
        route('filament.admin.resources.campaigns.edit', ['record' => $campaign]),
        route('filament.admin.resources.campaigns.create'),
        route('filament.admin.resources.message-templates.edit', ['record' => $campaign->template]),
        route('filament.admin.resources.message-templates.create'),
        route('filament.admin.resources.audience-segments.view', ['record' => $campaign->segment]),
        route('filament.admin.resources.audience-segments.edit', ['record' => $campaign->segment]),
        route('filament.admin.resources.audience-segments.create'),
        route('filament.admin.resources.workflows.view', ['record' => $workflow]),
        route('filament.admin.resources.workflows.edit', ['record' => $workflow]),
        route('filament.admin.resources.workflows.create'),
        route('filament.admin.resources.report-schedules.edit', ['record' => ReportSchedule::factory()->create()]),
        route('filament.admin.resources.report-schedules.create'),
        route('filament.admin.resources.invoices.view', ['record' => $draft = Invoice::factory()->withLine()->create()]),
        route('filament.admin.resources.invoices.edit', ['record' => $draft]),
        route('filament.admin.resources.invoices.create'),
        route('filament.admin.resources.proposals.view', ['record' => $proposal = Proposal::factory()->withLine()->withLine(ChargeFrequency::OneTime)->create()]),
        route('filament.admin.resources.proposals.edit', ['record' => $proposal]),
        route('filament.admin.resources.proposals.create'),
        route('filament.admin.resources.expenses.edit', ['record' => Expense::factory()->create()]),
        route('filament.admin.resources.expenses.create'),
        route('filament.admin.resources.client-reports.index'),
        route('filament.admin.resources.client-reports.view', ['record' => ClientReport::factory()->published()->create()]),
    ];

    foreach ($urls as $url) {
        $this->actingAs($admin)->get($url)->assertOk();
    }
});

it('offers no create, edit or delete pages for records that only integrations change', function () {
    $admin = User::factory()->admin()->create();
    $lead = Lead::factory()->create();

    expect(Route::has('filament.admin.resources.leads.create'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.leads.edit'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.audit-logs.edit'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.inbound-messages.edit'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.outbound-deliveries.edit'))->toBeFalse()
        ->and($admin->can('delete', $lead))->toBeFalse()
        ->and($admin->can('update', AuditLog::factory()->create()))->toBeFalse()
        ->and($admin->can('delete', $admin))->toBeFalse();
});
