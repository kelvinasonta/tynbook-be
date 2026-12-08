<?php

namespace Modules\Shared\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

/**
 * Base model for all per-company isolated Business OS tables.
 * Connections switch dynamically via Modules\Shared\Services\Tenancy\TenantDatabaseManager.
 */
abstract class TenantModel extends Model
{
    protected $connection = 'tenant';
}
