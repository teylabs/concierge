<?php

namespace Tey\Concierge\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * With RLS on, when migrations end (or there was nothing to migrate), the runtime role is granted every table and sequence again on the migrating
 * connection, and that login's default privileges are set for the tables it creates later (Rls::grantExisting). A table made before the default
 * privileges were in place, or by another login, is therefore granted by the deploy's own migrate rather than answering "permission denied". Only a
 * migrate "up" grants; unit tests skip it unless a test opts in (`concierge.tenancy.rls.grant_in_tests`); a refused grant throws, so the migrate fails loudly.
 * Skipped when the runtime connection is not PostgreSQL, when it logs in as the migrating login, or when its role does not exist yet.
 */
final class RuntimeGrants
{
    /** @param  string  $runtime  the runtime connection, read at boot: `migrate --database` (and an app's own switch) makes the migrator the default */
    public function __construct(private readonly string $runtime) {}

    /** @param  object  $event  Illuminate's MigrationsEnded or NoPendingMigrations */
    public function handle(object $event): void
    {
        if (($event->method ?? null) !== 'up' || ! config('concierge.tenancy.rls.enabled', false)) {
            return;
        }
        if (app()->runningUnitTests() && ! config('concierge.tenancy.rls.grant_in_tests', false)) {
            return;
        }
        $runtime = config('database.connections.'.$this->runtime.'.username');
        $migrating = DB::connection(app('migrator')->getConnection());
        if (! is_string($runtime) || config('database.connections.'.$this->runtime.'.driver') !== 'pgsql' || $migrating->getDriverName() !== 'pgsql') {
            return;
        }
        Rls::grantExisting($runtime, $migrating);
    }
}
