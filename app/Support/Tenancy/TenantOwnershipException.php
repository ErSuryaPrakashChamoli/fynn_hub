<?php

namespace App\Support\Tenancy;

use LogicException;

/**
 * Raised when a tenant-owned record would be written without an organization
 * or for an organization other than the current tenant.
 */
class TenantOwnershipException extends LogicException {}
