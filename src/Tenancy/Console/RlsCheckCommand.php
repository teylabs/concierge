<?php

namespace Tey\Concierge\Tenancy\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Tey\Concierge\Tenancy\Rls;
use Throwable;

/**
 * The production-readiness check for row-level security: the runtime connection is PostgreSQL, its role is neither a superuser nor BYPASSRLS
 * nor the owner of any table, every workspace table is protected and granted. Read-only. Fails (exit 1) on any problem, so a deploy step or a
 * health check can stop on it; with RLS off it passes, unless --require says the app needs it on.
 */
class RlsCheckCommand extends Command
{
    protected $signature = 'concierge:rls:check
        {--require : Fail when row-level security is off}
        {--json : Print outcome, connection, role and problems as JSON}';

    protected $description = 'Check that row-level security is ready for production: a runtime role that cannot bypass it, and every workspace table protected';

    public function handle(): int
    {
        $connection = Rls::connection();

        if (! config('concierge.tenancy.rls.enabled', false)) {
            return $this->report($this->option('require') ? 'off' : 'skipped', $connection, null, $this->option('require') ? ['row-level security is off (concierge.tenancy.rls.enabled)'] : []);
        }

        try {
            $db = DB::connection($connection);
            $driver = $db->getDriverName();
            $role = $driver === 'pgsql' ? (string) $db->selectOne('select current_user as name')->name : null;
        } catch (Throwable $error) {
            return $this->report('failed', $connection, null, ['the runtime connection '.$connection.' cannot be reached ('.get_class($error).')']);
        }

        if ($driver !== 'pgsql') {
            return $this->report('failed', $connection, null, ['row-level security is on, but the runtime connection '.$connection.' is '.$driver.', not PostgreSQL']);
        }

        $problems = Rls::problems();

        return $this->report($problems === [] ? 'ready' : 'failed', $connection, $role, $problems);
    }

    /** @param  list<string>  $problems */
    protected function report(string $outcome, string $connection, ?string $role, array $problems): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode(compact('outcome', 'connection', 'role', 'problems'), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif ($problems === []) {
            $this->info($outcome === 'ready'
                ? "Row-level security is ready: {$connection} connects as {$role}, which cannot bypass it."
                : 'Row-level security is off; nothing to check.');
        } else {
            foreach ($problems as $problem) {
                $this->error('Problem: '.$problem.'.');
            }
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
