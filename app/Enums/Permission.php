<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Everything a FynnHub user can be allowed to do. Roles grant permissions
 * (UserRole::permissions()); policies and Filament screens check them.
 */
enum Permission: string implements HasLabel
{
    case ViewLeads = 'leads.view';
    case RevealContactDetails = 'leads.reveal';
    case ManageLeads = 'leads.manage';
    case ManageSources = 'sources.manage';
    case ManageProducts = 'products.manage';
    case ManageApiClients = 'api_clients.manage';
    case ManageIntegrations = 'integrations.manage';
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
    case ViewAuditLog = 'audit.view';
    case ViewHorizon = 'horizon.view';

    public function getLabel(): string
    {
        return str($this->name)->headline()->toString();
    }
}
