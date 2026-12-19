<?php

namespace Tey\Concierge\Tenancy\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Tey\Concierge\Tenancy\Rls;
use Throwable;

/**
 * Creates (or reshapes) the PostgreSQL runtime role the app connects as with RLS on: NOBYPASSRLS, not the owner, DML only, with default privileges
 * for tables the migrator creates later. Runs on the admin (owner) connection. The password is read from an environment variable, never an argument.
 */
class RlsRoleCommand extends Command
{
    protected $signature = 'concierge:rls:role {role : The runtime role name}
        {--password-env=DB_RUNTIME_PASSWORD : The environment variable holding its password}
        {--database= : The admin connection (default concierge.tenancy.rls.admin_connection)}
        {--dry-run : Report whether the role would be created or updated, without changing anything}
        {--json : Print role, connection, outcome and warnings as JSON}';

    protected $description = 'Create or update the PostgreSQL runtime role for row-level security (NOBYPASSRLS, DML grants, default privileges)';

    public function handle(): int
    {
        $role = (string) $this->argument('role');
        $connection = (string) ($this->option('database') ?? config('concierge.tenancy.rls.admin_connection') ?? config('database.default'));
        $password = getenv((string) $this->option('password-env'));

        try {
            $db = DB::connection($connection);

            if ($db->getDriverName() !== 'pgsql') {
                return $this->refuse("Row-level security needs PostgreSQL; the {$connection} connection is {$db->getDriverName()}.", 'unsupported_driver');
            }

            $exists = $db->selectOne('select 1 from pg_roles where rolname = ?', [$role]) !== null;

            if ($this->option('dry-run')) {
                return $this->report($role, $connection, $exists ? 'would_update' : 'would_create', []);
            }

            $warnings = Rls::grantRuntimeRole($role, $password === false ? null : $password, $db);
        } catch (Throwable $error) {
            return $this->refuse('The runtime role was not set up: '.$error->getMessage(), 'database');
        }

        return $this->report($role, $connection, $exists ? 'updated' : 'created', $warnings);
    }

    /** @param  list<string>  $warnings */
    protected function report(string $role, string $connection, string $outcome, array $warnings): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode(compact('role', 'connection', 'outcome', 'warnings'), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        foreach ($warnings as $warning) {
            $this->warn('Warning: '.$warning.'.');
        }

        $this->info(match ($outcome) {
            'would_create', 'would_update' => "Runtime role {$role} would be ".substr($outcome, 6)."d on {$connection}.",
            default => "Runtime role {$role} is ready on {$connection}: NOBYPASSRLS, DML grants, default privileges for new tables.",
        });

        return self::SUCCESS;
    }

    protected function refuse(string $message, string $code): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode(['error' => $message, 'code' => $code], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
