<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Everything a member can be allowed to do inside an organization. Roles
 * grant permissions (UserRole::permissions()); policies and Filament screens
 * check them through User::hasPermission(), which reads the member's role in
 * the current organization.
 */
enum Permission: string implements HasLabel
{
    case ViewLeads = 'leads.view';
    case RevealContactDetails = 'leads.reveal';
    case ManageLeads = 'leads.manage';
    case ReviewLeads = 'leads.review';
    case ImportLeads = 'leads.import';
    case ManageSources = 'sources.manage';
    case ManageProducts = 'products.manage';
    case ManageApiClients = 'api_clients.manage';
    case ManageIntegrations = 'integrations.manage';
    case ManageDistribution = 'distribution.manage';
    case ManageStatusMappings = 'status_mappings.manage';
    case ViewDeliveries = 'deliveries.view';
    case RetryDeliveries = 'deliveries.retry';
    case ViewInboundMessages = 'inbound.view';
    case ReplayInboundMessages = 'inbound.replay';
    case ViewMonitoring = 'monitoring.view';
    case AcknowledgeAlerts = 'alerts.acknowledge';
    case ViewReports = 'reports.view';
    case ExportReports = 'reports.export';
    case ManageUsers = 'users.manage';
    case ManageWorkspaces = 'workspaces.manage';
    case ManageOrganization = 'organization.manage';
    case ViewAuditLog = 'audit.view';
    case ViewClients = 'clients.view';
    case ManageClients = 'clients.manage';
    case ManageProspects = 'prospects.manage';
    case ManageRequests = 'requests.manage';
    case UseClientPortal = 'portal.use';
    case ManageServices = 'services.manage';
    case ViewDelivery = 'delivery.view';
    case ManageDelivery = 'delivery.manage';
    case ViewContent = 'content.view';
    case ManageContent = 'content.manage';
    case ApproveContent = 'content.approve';
    case ManageAssets = 'assets.manage';
    case ManageSocial = 'social.manage';
    case ViewMarketing = 'marketing.view';
    case ManageMarketing = 'marketing.manage';
    case ViewFinance = 'finance.view';
    case ManageFinance = 'finance.manage';
    case LogTime = 'time.log';
    case HandlePrivacyRequests = 'privacy.requests';

    /**
     * Permissions meant for an agency's client users only. Staff roles never
     * get them, so the portal does not appear for the agency's own team.
     */
    public function isClientOnly(): bool
    {
        return $this === self::UseClientPortal;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::ManageUsers => 'Manage members',
            self::UseClientPortal => 'Use the client portal',
            default => str($this->name)->headline()->toString(),
        };
    }
}
