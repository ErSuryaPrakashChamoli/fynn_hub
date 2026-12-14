<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * A member's role inside one organization (stored on the membership). `Owner`
 * and `Admin` can do everything in their organization; only an owner can
 * change the organization's plan-level settings or other owners. `Client` is
 * an agency's client user, normally limited to its own workspace. `Employee`
 * is a membership with no access. Platform administration is separate
 * (`users.is_platform_admin`).
 */
enum UserRole: string implements HasLabel
{
    case Owner = 'owner';
    case Admin = 'admin';
    case IntegrationAdmin = 'integration_admin';
    case Operations = 'operations';
    case Analyst = 'analyst';
    case Auditor = 'auditor';
    case Client = 'client';
    case Employee = 'employee';

    public function getLabel(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Admin => 'Administrator',
            self::IntegrationAdmin => 'Integration Admin',
            self::Operations => 'Operations',
            self::Analyst => 'Analyst',
            self::Auditor => 'Auditor',
            self::Client => 'Client user',
            self::Employee => 'No access',
        };
    }

    public function canAccessPanel(): bool
    {
        return $this !== self::Employee;
    }

    /**
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => Permission::cases(),
            self::Admin => array_values(array_filter(Permission::cases(), fn (Permission $permission): bool => $permission !== Permission::ManageOrganization)),
            self::IntegrationAdmin => [
                Permission::ViewLeads,
                Permission::ManageSources,
                Permission::ManageProducts,
                Permission::ManageApiClients,
                Permission::ManageIntegrations,
                Permission::ManageStatusMappings,
                Permission::ViewDeliveries,
                Permission::RetryDeliveries,
                Permission::ViewInboundMessages,
                Permission::ReplayInboundMessages,
                Permission::ViewMonitoring,
                Permission::AcknowledgeAlerts,
                Permission::ViewReports,
            ],
            self::Operations => [
                Permission::ViewLeads,
                Permission::RevealContactDetails,
                Permission::ManageLeads,
                Permission::ReviewLeads,
                Permission::ImportLeads,
                Permission::ManageDistribution,
                Permission::ViewDeliveries,
                Permission::RetryDeliveries,
                Permission::ViewInboundMessages,
                Permission::ViewMonitoring,
                Permission::AcknowledgeAlerts,
                Permission::ViewReports,
                Permission::ExportReports,
            ],
            self::Analyst => [
                Permission::ViewLeads,
                Permission::ViewDeliveries,
                Permission::ViewReports,
                Permission::ExportReports,
            ],
            self::Auditor => [
                Permission::ViewLeads,
                Permission::ViewDeliveries,
                Permission::ViewInboundMessages,
                Permission::ViewMonitoring,
                Permission::ViewReports,
                Permission::ViewAuditLog,
            ],
            self::Client => [
                Permission::ViewLeads,
                Permission::ViewReports,
                Permission::ExportReports,
            ],
            self::Employee => [],
        };
    }

    public function grants(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }
}
