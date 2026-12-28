<?php

namespace Workbench\App\Models;

use Spatie\Multitenancy\Concerns\UsesMultitenancyConfig;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Models\Concerns\ImplementsTenant;

/** The workbench workspace as a spatie/laravel-multitenancy tenant, for the tenancy tests. */
class TenantWorkspace extends Workspace implements IsTenant
{
    use ImplementsTenant, UsesMultitenancyConfig;

    protected $table = 'workspaces';
}
