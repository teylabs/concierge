<?php

namespace Tey\Concierge\Tests\Tenancy;

use Illuminate\Contracts\Config\Repository;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\Multitenancy\MultitenancyServiceProvider;
use Tey\Concierge\Tenancy\Tasks\ConciergeContextTask;
use Tey\Concierge\Tenancy\Tasks\FlushFeatureCacheTask;
use Tey\Concierge\Tests\TestCase;
use Workbench\App\Models\TenantWorkspace;

/**
 * Row-level security on from boot, with spatie/laravel-multitenancy (the workbench workspace as its tenant, Concierge's switch tasks) and
 * spatie/laravel-activitylog installed. RLS itself is enforced only on PostgreSQL (CONCIERGE_TEST_DB=pgsql); elsewhere it is a no-op.
 */
class TenancyTestCase extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), MultitenancyServiceProvider::class, ActivitylogServiceProvider::class];
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('concierge.models.workspace', TenantWorkspace::class);
        $app['config']->set('concierge.tenancy.rls.enabled', true);
    }

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        tap($app['config'], function (Repository $config) {
            $config->set('concierge.models.workspace', TenantWorkspace::class);
            $config->set('multitenancy.tenant_model', TenantWorkspace::class);
            $config->set('multitenancy.switch_tenant_tasks', [ConciergeContextTask::class, FlushFeatureCacheTask::class]);
            $config->set('multitenancy.queues_are_tenant_aware_by_default', false);
        });
    }
}
