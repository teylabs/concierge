<?php

namespace Tey\Concierge\Tenancy;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedHandler;
use RuntimeException;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Jobs\NotTenantAware;
use Spatie\Multitenancy\Jobs\TenantAware;
use Tey\Concierge\Concierge;

/**
 * The queue's job runner with RLS on. A tenant-aware job (spatie's `TenantAware`, `multitenancy.tenant_aware_jobs`, or every job not declared otherwise
 * when `queues_are_tenant_aware_by_default` is on) runs in one transaction carrying its workspace id (Rls::within): the tenant spatie restored from the
 * payload before the job started (with no Spatie tenant model, Concierge's current workspace). With neither it fails closed (`rls_workspace_required`) before its middleware or
 * handle() runs. Any other job (`NotTenantAware`, `multitenancy.not_tenant_aware_jobs`, or undeclared with the default off) runs with no workspace id
 * set, so protected tables show it nothing and refuse its inserts. The rule is spatie's own, so the two never disagree. Concierge binds it as the
 * queue's CallQueuedHandler when RLS is on and spatie/laravel-multitenancy is installed.
 */
class RlsQueuedHandler extends CallQueuedHandler
{
    protected function dispatchThroughMiddleware(Job $job, $command)
    {
        if (! Rls::enabled()) {
            return parent::dispatchThroughMiddleware($job, $command);
        }
        if (! self::tenantAware($command)) {
            // Run synchronously inside a workspace (dispatchSync, the sync queue), it would otherwise share the caller's transaction and its id.
            return Rls::outside(fn (): mixed => parent::dispatchThroughMiddleware($job, $command));
        }
        $workspace = self::currentWorkspace()
            ?? throw new RuntimeException('rls_workspace_required: '.(is_object($command) ? $command::class : get_debug_type($command)).' ran with no current workspace');

        return Rls::within((int) $workspace->getKey(), fn (): mixed => parent::dispatchThroughMiddleware($job, $command));
    }

    /**
     * Restoring a job's models reads the database before dispatchThroughMiddleware() runs, so a model on a protected table would read as missing.
     * With a workspace current (Spatie made the tenant current for a tenant-aware job), the job is restored inside that workspace.
     */
    protected function getCommand(array $data)
    {
        $workspace = Rls::enabled() ? self::currentWorkspace() : null;

        return $workspace === null
            ? parent::getCommand($data)
            : Rls::within((int) $workspace->getKey(), fn (): mixed => parent::getCommand($data));
    }

    /** With a Spatie tenant model, its current tenant is the only source: a context left over from the caller must not stand in for it. */
    private static function currentWorkspace(): ?object
    {
        $tenant = config('multitenancy.tenant_model');

        return is_string($tenant) && is_a($tenant, IsTenant::class, true) ? $tenant::current() : app(Concierge::class)->context()->current();
    }

    /**
     * Spatie's order: the interfaces, then the lists, then the default. A queued mailable, notification, listener or any other wrapper in
     * `multitenancy.queueable_to_job` is declared on what it wraps, read as Spatie reads it (a method of that name, else the property).
     */
    public static function tenantAware(mixed $command): bool
    {
        $inner = self::unwrap($command);
        $class = is_object($inner) ? $inner::class : (string) $inner;
        if (is_a($class, (string) config('multitenancy.tenant_aware_interface', TenantAware::class), true)) {
            return true;
        }
        if (is_a($class, (string) config('multitenancy.not_tenant_aware_interface', NotTenantAware::class), true)) {
            return false;
        }
        $listed = fn (string $key): bool => in_array($class, (array) config($key, []), true) || (is_object($command) && in_array($command::class, (array) config($key, []), true));
        if ($listed('multitenancy.tenant_aware_jobs')) {
            return true;
        }
        if ($listed('multitenancy.not_tenant_aware_jobs')) {
            return false;
        }

        return config('multitenancy.queues_are_tenant_aware_by_default') === true;
    }

    private static function unwrap(mixed $command): mixed
    {
        if (! is_object($command)) {
            return $command;
        }
        $wraps = (array) config('multitenancy.queueable_to_job', []);
        $member = $wraps[$command::class] ?? null;
        if (! is_string($member)) {
            return $command;
        }

        return method_exists($command, $member) ? $command->{$member}() : ($command->{$member} ?? $command);
    }
}
