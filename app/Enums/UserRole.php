<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * A member's role inside one organization (stored on the membership). `Owner`
 * and `Admin` can do everything in their organization; only an owner can
 * change the organization's plan-level settings or other owners. `Client` is
 * an agency's client user, always limited to its own workspaces, who sees
 * the client portal. `AccountManager` runs an agency's client relationships
 * and sales pipeline. `Custom` takes its permissions from one of the
 * organization's own roles (`memberships.custom_role_id`). `Employee`
 * is a membership with no access. Platform administration is separate
 * (`users.is_platform_admin`).
 */
enum UserRole: string implements HasLabel
{
    case Owner = 'owner';
    case Admin = 'admin';
    case IntegrationAdmin = 'integration_admin';
    case Operations = 'operations';
    case AccountManager = 'account_manager';
    case Analyst = 'analyst';
    case Auditor = 'auditor';
    case Client = 'client';
    case Custom = 'custom';
    case Employee = 'employee';

    public function getLabel(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Admin => 'Administrator',
            self::IntegrationAdmin => 'Integration Admin',
            self::Operations => 'Operations',
            self::AccountManager => 'Account manager',
            self::Analyst => 'Analyst',
            self::Auditor => 'Auditor',
            self::Client => 'Client user',
            self::Custom => 'Custom role',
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
            self::Owner => self::staffPermissions(),
            self::Admin => array_values(array_filter(self::staffPermissions(), fn (Permission $permission): bool => $permission !== Permission::ManageOrganization)),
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
                Permission::ViewClients,
                Permission::LogTime,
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
                Permission::ViewClients,
                Permission::ManageRequests,
                Permission::ViewDelivery,
                Permission::ManageDelivery,
                Permission::ViewContent,
                Permission::ManageContent,
                Permission::ManageAssets,
                Permission::ManageSocial,
                Permission::ViewMarketing,
                Permission::ManageMarketing,
                Permission::LogTime,
            ],
            self::AccountManager => [
                Permission::ViewLeads,
                Permission::ViewReports,
                Permission::ExportReports,
                Permission::ViewClients,
                Permission::ManageClients,
                Permission::ManageProspects,
                Permission::ManageRequests,
                Permission::ManageServices,
                Permission::ViewDelivery,
                Permission::ManageDelivery,
                Permission::ViewContent,
                Permission::ManageContent,
                Permission::ApproveContent,
                Permission::ManageAssets,
                Permission::ManageSocial,
                Permission::ViewMarketing,
                Permission::ManageMarketing,
                Permission::ViewFinance,
                Permission::LogTime,
            ],
            self::Analyst => [
                Permission::ViewLeads,
                Permission::ViewDeliveries,
                Permission::ViewReports,
                Permission::ExportReports,
                Permission::ViewClients,
                Permission::ViewDelivery,
                Permission::ViewContent,
                Permission::ViewMarketing,
                Permission::ViewFinance,
                Permission::LogTime,
            ],
            self::Auditor => [
                Permission::ViewLeads,
                Permission::ViewDeliveries,
                Permission::ViewInboundMessages,
                Permission::ViewMonitoring,
                Permission::ViewReports,
                Permission::ViewAuditLog,
                Permission::ViewClients,
                Permission::ViewDelivery,
                Permission::ViewContent,
                Permission::ViewMarketing,
                Permission::ViewFinance,
            ],
            self::Client => [
                Permission::ViewLeads,
                Permission::ViewReports,
                Permission::ExportReports,
                Permission::UseClientPortal,
            ],
            self::Custom, self::Employee => [],
        };
    }

    /**
     * Every permission except the client-only ones.
     *
     * @return list<Permission>
     */
    private static function staffPermissions(): array
    {
        return array_values(array_filter(Permission::cases(), fn (Permission $permission): bool => ! $permission->isClientOnly()));
    }

    /**
     * Whether members with this role must be limited to selected workspaces.
     */
    public function requiresSelectedWorkspaces(): bool
    {
        return $this === self::Client;
    }

    public function grants(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }
}
