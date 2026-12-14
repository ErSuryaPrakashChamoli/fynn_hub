<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * FynnHub's fixed roles. `Admin` is the Super Admin. `Employee` is an account
 * with no FynnHub access (for example a new or suspended user).
 */
enum UserRole: string implements HasLabel
{
    case Admin = 'admin';
    case IntegrationAdmin = 'integration_admin';
    case Operations = 'operations';
    case Analyst = 'analyst';
    case Auditor = 'auditor';
    case Employee = 'employee';

    public function getLabel(): string
    {
        return match ($this) {
            self::Admin => 'Super Admin',
            self::IntegrationAdmin => 'Integration Admin',
            self::Operations => 'Operations',
            self::Analyst => 'Analyst',
            self::Auditor => 'Auditor',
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
            self::Admin => Permission::cases(),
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
                Permission::ViewHorizon,
            ],
            self::Operations => [
                Permission::ViewLeads,
                Permission::RevealContactDetails,
                Permission::ManageLeads,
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
            self::Employee => [],
        };
    }

    public function grants(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }
}
