<?php

namespace Tey\Concierge\Tenancy;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tey\Concierge\Models\SupportGrant;
use Tey\Concierge\Models\SupportSession;
use Tey\Concierge\Support\ConciergeModels;
use Throwable;

/**
 * PostgreSQL row-level security: a second tenant lock under the app's own workspace scoping. Opt-in (`concierge.tenancy.rls.enabled`) and PostgreSQL only;
 * on any other driver every method here is a no-op and nothing is enforced by the database. Taken over from tey/kit, whose policies read
 * `kit.workspace_id`: a kit app sets `concierge.tenancy.rls.setting` to that name and keeps its policies.
 *
 * A protected table carries the policy `workspace_id = the transaction's setting()`. The id is set only with `set_config(..., true)` (SET LOCAL)
 * inside a transaction, never for the session, so it ends with the transaction and cannot reach the next request or job on a reused or pooled
 * connection. With no id set, a protected table shows no rows and refuses every insert.
 */
final class Rls
{
    /** The default transaction setting the policies read. */
    public const SETTING = 'concierge.workspace_id';

    /** The default policy name on the protected tables. */
    public const POLICY = 'workspace_isolation';

    /** Policy names that also count as protecting a table: tey/kit's, so a kit app's existing tables pass the guard. */
    public const KNOWN_POLICIES = ['workspace_isolation', 'kit_workspace'];

    /** The default tenant tables (`concierge.tenancy.rls.tenant_tables`): Spatie's media and activity log, by their type columns. */
    public const TENANT_TABLES = ['media' => ['type_column' => 'model_type'], 'activity_log' => ['type_column' => 'subject_type']];

    /**
     * The tables whose rows the app's code does not stamp with a workspace itself, each with its type column and, when given, its shared types.
     *
     * @return array<string, array{type_column?: string, shared?: list<string|null>}>
     */
    public static function tenantTables(): array
    {
        return (array) config('concierge.tenancy.rls.tenant_tables', self::TENANT_TABLES);
    }

    /** The transaction setting the policies read (`concierge.tenancy.rls.setting`). A custom name must contain a dot, as PostgreSQL requires. */
    public static function setting(): string
    {
        return (string) config('concierge.tenancy.rls.setting', self::SETTING);
    }

    /** The policy name protect() creates (`concierge.tenancy.rls.policy`). */
    public static function policy(): string
    {
        return (string) config('concierge.tenancy.rls.policy', self::POLICY);
    }

    /** Whether RLS is on and the runtime connection is PostgreSQL. */
    public static function enabled(): bool
    {
        return (bool) config('concierge.tenancy.rls.enabled', false) && self::driver(self::connection()) === 'pgsql';
    }

    /** The runtime (app) connection: NOBYPASSRLS, not the tables' owner. */
    public static function connection(): string
    {
        return (string) (config('concierge.tenancy.rls.connection') ?? config('database.default'));
    }

    /**
     * Runs `$fn` with the workspace id set for the transaction. Outside a transaction it opens one around `$fn` (a request-wide or job-wide
     * transaction); inside one it sets the id for the rest of `$fn` and puts the previous value back afterwards, also when `$fn` throws.
     * Off, or on another driver, it just runs `$fn`.
     *
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function within(int $workspaceId, Closure $fn): mixed
    {
        if (! self::enabled()) {
            return $fn();
        }
        $db = DB::connection(self::connection());
        if ($db->transactionLevel() === 0) {
            return $db->transaction(function () use ($db, $workspaceId, $fn): mixed {
                self::set($db, (string) $workspaceId);

                return $fn();
            });
        }
        $previous = self::read($db);
        // Already this workspace's (a page's nested runs for the workspace it is in): nothing to set and nothing to put back. The value is the
        // transaction's, remembered only while it is known (see $known), so a change made any other way is still seen.
        if ($previous === (string) $workspaceId) {
            return $fn();
        }
        self::set($db, (string) $workspaceId);
        try {
            return $fn();
        } finally {
            try {
                self::set($db, $previous ?? '');
            } catch (Throwable) {
                // An aborted transaction refuses every statement; it rolls back, and the setting with it.
            }
        }
    }

    /**
     * Runs `$fn` with no workspace id set: inside a transaction that carries one (a job run synchronously inside a workspace), the id is cleared
     * for the rest of `$fn` and put back afterwards, also when `$fn` throws. Outside a transaction, or off, it just runs `$fn`.
     *
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function outside(Closure $fn): mixed
    {
        if (! self::enabled()) {
            return $fn();
        }
        $db = DB::connection(self::connection());
        if ($db->transactionLevel() === 0 || ($previous = self::read($db)) === null) {
            return $fn();
        }
        self::set($db, '');
        try {
            return $fn();
        } finally {
            try {
                self::set($db, $previous);
            } catch (Throwable) {
                // An aborted transaction refuses every statement; it rolls back, and the setting with it.
            }
        }
    }

    /** The workspace id the current transaction carries, or null (none set, RLS off, or another driver). */
    public static function current(): ?int
    {
        if (! self::enabled()) {
            return null;
        }
        $value = self::read(DB::connection(self::connection()));

        return $value === null ? null : (int) $value;
    }

    /**
     * Migration helper, run after the table exists: enables and forces row-level security on `$table` and (re)creates the workspace policy. Idempotent.
     * A no-op while RLS is off or the connection is not PostgreSQL. Runs on `$connection`, else concierge.tenancy.rls.admin_connection, else the
     * default connection (which `migrate --database` sets): the tables' owner, never the runtime role.
     */
    public static function protect(string $table, string $column = 'workspace_id', ?string $policy = null, ?string $connection = null): void
    {
        $db = config('concierge.tenancy.rls.enabled', false) ? self::owner($connection) : null;
        if ($db?->getDriverName() !== 'pgsql') {
            return;
        }
        $policy ??= self::policy();
        $t = self::identifier($table);
        $c = self::identifier($column);
        $match = $c.' = nullif(current_setting('.$db->getPdo()->quote(self::setting()).', true), \'\')::bigint';
        $db->statement('alter table '.$t.' enable row level security');
        $db->statement('alter table '.$t.' force row level security');
        $db->statement('drop policy if exists '.self::identifier($policy).' on '.$t);
        $db->statement('create policy '.self::identifier($policy).' on '.$t.' using ('.$match.') with check ('.$match.')');
    }

    /**
     * The connection protect() and unprotect() alter tables on: the one passed, else, when the migration runs on PostgreSQL (the default
     * connection, which `migrate --database` sets), the admin connection or that one. Null when the migration runs on another driver, such
     * as an app's SQLite tests, so the admin connection is never opened there.
     */
    private static function owner(?string $connection): ?Connection
    {
        if ($connection === null) {
            $default = (string) config('database.default');
            if (self::driver($default) !== 'pgsql') {
                return null;
            }
            $admin = config('concierge.tenancy.rls.admin_connection');
            $connection = is_string($admin) ? $admin : $default;
        }

        return DB::connection($connection);
    }

    /**
     * Migration helper for a table whose rows the app's code does not stamp with a workspace itself, such as Spatie's `media` and `activity_log`
     * (Hubcommons' and Bluecone's feed tables are the model). Adds a nullable, indexed `workspace_id` column when the table has none, on any driver.
     * With RLS on and PostgreSQL, it adds a trigger that fills a new row's empty `workspace_id` from the transaction's workspace and refuses the
     * row when there is none (`workspace_required`), so a row written outside a workspace fails rather than coming out unprotected, then protects
     * the table. `$shared` lists the values of `$typeColumn` (morph types; null for a row with none) whose rows belong to no workspace, such as a
     * person's avatar: the trigger leaves them as written, and the policy shows every workspace those rows while their `workspace_id` is null.
     * Rows already in the table keep a null `workspace_id`; one of any other type is shown to no workspace until the app fills it. With `$fill`
     * false the trigger never fills: a row the app's code wrote with no `workspace_id` (one whose owning record it could not see) is refused
     * (`workspace_required`) rather than taking the transaction's workspace, so the app's own stamping stays the only source. Idempotent.
     *
     * @param  list<string|null>  $shared
     */
    public static function stamp(string $table, array $shared = [], string $typeColumn = 'model_type', ?string $connection = null, bool $fill = true): void
    {
        $owner = config('concierge.tenancy.rls.enabled', false) ? self::owner($connection) : null;
        $schema = ($owner ?? DB::connection($connection))->getSchemaBuilder();
        if (! $schema->hasColumn($table, 'workspace_id')) {
            $schema->table($table, function (Blueprint $t): void {
                $t->unsignedBigInteger('workspace_id')->nullable()->index();
            });
        }
        if ($owner?->getDriverName() !== 'pgsql') {
            return;
        }
        $pdo = $owner->getPdo();
        $t = self::identifier($table);
        $type = self::identifier($typeColumn);
        $setting = 'nullif(current_setting('.$pdo->quote(self::setting()).', true), \'\')::bigint';
        $types = array_values(array_filter($shared, 'is_string'));
        // Whether a row's type is shared, written for the trigger's new row ('new.') and for the policy's table row ('').
        $isShared = fn (string $row): string => implode(' or ', array_filter([
            in_array(null, $shared, true) ? $row.$type.' is null' : null,
            $types === [] ? null : $row.$type.' in ('.implode(', ', array_map(fn (string $value): string => $pdo->quote($value), $types)).')',
        ])) ?: 'false';
        $exempt = $isShared('new.');
        $fillFrom = $fill ? $setting : 'null';
        $function = self::identifier(substr('concierge_stamp_'.$table, 0, 63));
        $owner->statement(<<<SQL
            create or replace function {$function}() returns trigger language plpgsql as \$stamp\$
            begin
                if new.workspace_id is null and not coalesce({$exempt}, false) then
                    new.workspace_id := {$fillFrom};
                    if new.workspace_id is null then
                        raise exception 'workspace_required: a row in % needs a workspace', TG_TABLE_NAME using errcode = 'check_violation';
                    end if;
                end if;
                return new;
            end
            \$stamp\$
            SQL);
        $owner->statement('drop trigger if exists concierge_stamp on '.$t);
        $owner->statement('create trigger concierge_stamp before insert or update on '.$t.' for each row execute function '.$function.'()');
        if ($shared === []) {
            self::protect($table, connection: $connection);

            return;
        }
        // A null row is shared only when its type is: a row of any other type with none (one written before the table was stamped) is shown
        // to no workspace until the app fills its workspace_id, rather than to every one.
        $match = '(workspace_id = '.$setting.' or (workspace_id is null and coalesce('.$isShared('').', false)))';
        $owner->statement('alter table '.$t.' enable row level security');
        $owner->statement('alter table '.$t.' force row level security');
        $owner->statement('drop policy if exists '.self::identifier(self::policy()).' on '.$t);
        $owner->statement('create policy '.self::identifier(self::policy()).' on '.$t.' using '.$match.' with check '.$match);
    }

    /** The reverse of stamp(), for a migration's down(): drops the trigger and the policy, and keeps the column and its values. */
    public static function unstamp(string $table, ?string $connection = null): void
    {
        $db = self::owner($connection);
        if ($db?->getDriverName() !== 'pgsql') {
            return;
        }
        $db->statement('drop trigger if exists concierge_stamp on '.self::identifier($table));
        $db->statement('drop function if exists '.self::identifier(substr('concierge_stamp_'.$table, 0, 63)).'()');
        self::unprotect($table, connection: $connection);
    }

    /** The reverse of protect(), for a migration's down(). */
    public static function unprotect(string $table, ?string $policy = null, ?string $connection = null): void
    {
        $db = self::owner($connection);
        if ($db?->getDriverName() !== 'pgsql') {
            return;
        }
        $policy ??= self::policy();
        $t = self::identifier($table);
        $db->statement('drop policy if exists '.self::identifier($policy).' on '.$t);
        $db->statement('alter table '.$t.' no force row level security');
        $db->statement('alter table '.$t.' disable row level security');
    }

    /**
     * The guard: tables in the current schema with a workspace_id column that lack RLS, FORCE or the policy, less `concierge.tenancy.rls.except`.
     *
     * @return list<string>
     */
    public static function unprotected(?string $connection = null, string $column = 'workspace_id'): array
    {
        $db = DB::connection($connection ?? self::connection());
        if ($db->getDriverName() !== 'pgsql') {
            return [];
        }
        $rows = $db->select(<<<'SQL'
            select c.relname as name from pg_class c join pg_namespace n on n.oid = c.relnamespace
            where c.relkind in ('r', 'p') and n.nspname = current_schema()
              and exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = ? and not a.attisdropped)
              and not (c.relrowsecurity and c.relforcerowsecurity and exists (select 1 from pg_policy p where p.polrelid = c.oid and p.polname = any(?::text[])))
            order by c.relname
            SQL, [$column, '{'.implode(',', array_unique([self::policy(), ...self::KNOWN_POLICIES])).'}']);
        $except = [...(array) config('concierge.tenancy.rls.except', []), ...self::platformTables($column)];

        return array_values(array_filter(array_map(fn (object $row): string => (string) $row->name, $rows), fn (string $name): bool => ! in_array($name, $except, true)));
    }

    /**
     * Concierge's own tables, and Spatie's when its team key is the RLS column. They carry a workspace_id but are read before concierge.rls
     * sets one (resolving the current workspace, checking membership and roles) or with no workspace at all (an invitation opened by its
     * token, a global role), so they are never protected and never reported. Names come from the configured models, so a renamed table counts.
     *
     * @return list<string>
     */
    private static function platformTables(string $column): array
    {
        $models = [ConciergeModels::membership(), ConciergeModels::membershipScope(), ConciergeModels::ownership(), ConciergeModels::invitation(), ConciergeModels::tenantInvitation(), SupportGrant::class, SupportSession::class];
        $tables = array_map(fn (string $model): string => (new $model)->getTable(), $models);
        if (config('permission.column_names.team_foreign_key') === $column) {
            foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $key) {
                $tables[] = (string) config('permission.table_names.'.$key, $key);
            }
        }

        return $tables;
    }

    /**
     * Why RLS is not enforced as configured, for the preflight; empty when it is, or when it is off. Fails closed: a runtime role that is a superuser,
     * has BYPASSRLS or owns a table in the schema, an unprotected workspace table, a table in concierge.tenancy.rls.tenant_tables with no workspace_id
     * column, or a runtime connection that cannot be reached is each a problem.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        if (! config('concierge.tenancy.rls.enabled', false)) {
            return [];
        }
        $name = self::connection();
        if (self::driver($name) !== 'pgsql') {
            return [];
        }
        if ($name === config('concierge.tenancy.rls.admin_connection')) {
            return ['the runtime connection '.$name.' is the admin connection: the app would run as the migrator'];
        }
        try {
            $db = DB::connection($name);
            $role = $db->selectOne('select current_user as name, rolsuper as super, rolbypassrls as bypass from pg_roles where rolname = current_user');
            $owned = $db->select('select tablename from pg_tables where schemaname = current_schema() and tableowner = current_user order by tablename');
            $unprotected = self::unprotected($name);
            $ungranted = self::ungranted($db);
            $schema = $db->getSchemaBuilder();
            $unstamped = array_values(array_filter(array_keys(self::tenantTables()), fn (string $table): bool => $schema->hasTable($table) && ! $schema->hasColumn($table, 'workspace_id')));
        } catch (Throwable $error) {
            return ['the runtime connection '.$name.' cannot be checked ('.get_class($error).')'];
        }
        $problems = [];
        if ($role->super) {
            $problems[] = 'the runtime role '.$role->name.' is a superuser, which bypasses RLS';
        }
        if ($role->bypass) {
            $problems[] = 'the runtime role '.$role->name.' has BYPASSRLS';
        }
        if ($owned !== []) {
            $problems[] = 'the runtime role '.$role->name.' owns '.implode(', ', array_map(fn (object $row): string => $row->tablename, $owned)).' (an owner can turn RLS off)';
        }
        if ($unprotected !== []) {
            $problems[] = 'workspace tables without the RLS policy: '.implode(', ', $unprotected).' (protect them with Rls::protect() in a migration, or list them in concierge.tenancy.rls.except)';
        }
        if ($unstamped !== []) {
            $problems[] = 'tenant tables without a workspace_id column: '.implode(', ', $unstamped).' (stamp them with Rls::stamp() in a migration, or remove them from concierge.tenancy.rls.tenant_tables)';
        }
        foreach (['r' => ['tables', 'SELECT, INSERT, UPDATE and DELETE'], 'S' => ['sequences', 'USAGE']] as $kind => [$noun, $privileges]) {
            $names = array_map(fn (object $row): string => $row->name, array_values(array_filter($ungranted, fn (object $row): bool => ($kind === 'r' ? in_array($row->kind, ['r', 'p'], true) : $row->kind === 'S'))));
            if ($names !== []) {
                $problems[] = 'the runtime role '.$role->name.' lacks '.$privileges.' on '.count($names).' '.$noun.': '.implode(', ', array_slice($names, 0, 5)).(count($names) > 5 ? ', …' : '')
                    .' (php artisan migrate on the admin connection grants them again, as does concierge:rls:role)';
            }
        }

        return $problems;
    }

    /**
     * The tables (kind `r` or `p`) and sequences (`S`) in the current schema that `$db`'s login cannot use: SELECT, INSERT, UPDATE and DELETE, or USAGE.
     * has_table_privilege() with a list is true for any one of them, so each privilege is asked alone. For the preflight, and for /up (HealthChecks).
     *
     * @return list<object{name: string, kind: string}>
     */
    public static function ungranted(Connection $db): array
    {
        return array_values($db->select("select c.relname as name, c.relkind as kind from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and ((c.relkind in ('r', 'p') and not (has_table_privilege(c.oid, 'SELECT') and has_table_privilege(c.oid, 'INSERT') and has_table_privilege(c.oid, 'UPDATE') and has_table_privilege(c.oid, 'DELETE'))) or (c.relkind = 'S' and not has_sequence_privilege(c.oid, 'USAGE'))) order by c.relkind, c.relname"));
    }

    /**
     * Creates the runtime role, or brings an existing one back to the runtime shape, on the current (admin) connection: LOGIN, NOSUPERUSER, NOBYPASSRLS,
     * NOINHERIT, no CREATEDB or CREATEROLE; DML on every table in the schema (no TRUNCATE, which skips RLS) and the sequences, now and, through
     * ALTER DEFAULT PRIVILEGES, for tables the current role creates later, and those another login that owns tables here creates, where this login may.
     * A null password leaves an existing role's password alone.
     *
     * @return list<string> warnings: the table owners whose default privileges could not be set
     */
    public static function grantRuntimeRole(string $role, ?string $password, ?Connection $db = null): array
    {
        $db ??= DB::connection();
        if ($db->getDriverName() !== 'pgsql') {
            throw new RuntimeException('The runtime role is PostgreSQL only.');
        }
        $r = self::identifier($role);
        $current = $db->selectOne('select rolcanlogin, rolsuper, rolbypassrls, rolinherit, rolcreatedb, rolcreaterole from pg_roles where rolname = ?', [$role]);
        if ($current === null && ($password === null || $password === '')) {
            throw new InvalidArgumentException('A new runtime role needs a password.');
        }
        // An existing role is altered only where it differs from the runtime shape: on a host whose owner is not a superuser (Neon, Laravel Cloud),
        // ALTER ROLE ... NOSUPERUSER is refused even when nothing would change, so a re-run must not issue it. A role that really is a superuser or
        // bypasses RLS still gets the ALTER, and fails loudly if this connection may not make it.
        $want = ['rolcanlogin' => 'login', 'rolsuper' => 'nosuperuser', 'rolbypassrls' => 'nobypassrls', 'rolinherit' => 'noinherit', 'rolcreatedb' => 'nocreatedb', 'rolcreaterole' => 'nocreaterole'];
        $options = $current === null
            ? array_values($want)
            : array_values(array_filter($want, fn (string $option, string $column): bool => (bool) $current->{$column} !== ($column === 'rolcanlogin'), ARRAY_FILTER_USE_BOTH));
        if ($password !== null && $password !== '') {
            $options[] = 'password '.$db->getPdo()->quote($password);
        }
        if ($current === null || $options !== []) {
            $db->statement(($current === null ? 'create role ' : 'alter role ').$r.' '.implode(' ', $options));
        }
        $schema = (string) $db->selectOne('select current_schema() as name')->name;
        $skipped = self::grant($db, $r, self::identifier($schema));
        // The tables may belong to a login other than this one (an owner Laravel Cloud injects, a migrator that changed): its default privileges are the
        // ones its new tables get, so they are set too where this login may (a member of that role, or a superuser). Refused, it warns and goes on.
        $warnings = $skipped === [] ? [] : ['this login may not grant '.implode(', ', array_slice($skipped, 0, 5)).(count($skipped) > 5 ? ', …' : '').' (another role owns them): run concierge:rls:role as their owner too'];
        $owners = $db->select('select distinct tableowner as name from pg_tables where schemaname = ? and tableowner not in (current_user, ?) order by tableowner', [$schema, $role]);
        foreach ($owners as $owner) {
            try {
                $db->transaction(function () use ($db, $owner, $r, $schema): void {
                    foreach (['select, insert, update, delete on tables', 'usage, select, update on sequences'] as $grant) {
                        $db->statement('alter default privileges for role '.self::identifier($owner->name).' in schema '.self::identifier($schema).' grant '.$grant.' to '.$r);
                    }
                });
            } catch (Throwable $error) {
                $warnings[] = 'the tables here belong to '.$owner->name.', whose default privileges this login may not set ('.trim(strtok($error->getMessage(), "\n")).'): its new tables are granted only when the migrate that creates them ends';
            }
        }

        return $warnings;
    }

    /**
     * Grants an existing runtime role every table and sequence in the schema and sets the current role's default privileges for its later tables, on the
     * current (admin) connection; the role itself is never created or altered. Runs after every migrate (RuntimeGrants), so a table made by another login,
     * or before the role's default privileges were in place, is granted by the next deploy. Idempotent. Skipped, returning false, off PostgreSQL, when
     * the runtime role is the login running it, or when no such role exists.
     */
    public static function grantExisting(string $role, ?Connection $db = null): bool
    {
        $db ??= DB::connection();
        if ($db->getDriverName() !== 'pgsql' || $role === '') {
            return false;
        }
        $state = $db->selectOne('select current_user as login, current_schema() as schema, exists (select 1 from pg_roles where rolname = ?) as found', [$role]);
        if ($state->login === $role || ! $state->found) {
            return false;
        }
        self::grant($db, self::identifier($role), self::identifier((string) $state->schema));

        return true;
    }

    /** DML (no TRUNCATE) on every table and the sequences in the schema, and the current role's default privileges for the ones it creates later. */
    /**
     * Grants the runtime role the schema's tables and sequences, one by one, where this login may grant them (it owns them, or holds the grant
     * option), so a non-superuser owner on a managed host is never stopped by a table another role owns. Returns what it could not grant.
     *
     * @return list<string>
     */
    private static function grant(Connection $db, string $role, string $schema): array
    {
        $name = $db->getPdo()->quote(trim($schema, '"'));
        $skipped = [];
        if ($db->selectOne('select has_schema_privilege('.$name.", 'usage with grant option') as grantable")->grantable) {
            $db->statement('grant usage on schema '.$schema.' to '.$role);
        } else {
            $skipped[] = 'schema '.trim($schema, '"');
        }
        // Every relation the old "all tables in schema" grant covered (tables, partitions, views, materialized views, foreign tables) and the
        // sequences, each only when this login holds the grant option for every privilege it is about to grant.
        $grantable = static fn (string $check, array $privileges): string => implode(' and ', array_map(fn (string $privilege): string => $check."(c.oid, '".$privilege." with grant option')", $privileges));
        $objects = $db->select('select c.relname as name, c.relkind as kind, case when c.relkind = \'S\' then '.$grantable('has_sequence_privilege', ['usage', 'select', 'update'])
            .' else '.$grantable('has_table_privilege', ['select', 'insert', 'update', 'delete']).' end as grantable'
            .' from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = '.$name." and c.relkind in ('r', 'p', 'v', 'm', 'f', 'S') order by c.relname");
        foreach ($objects as $object) {
            if (! $object->grantable) {
                $skipped[] = $object->name;

                continue;
            }
            $db->statement($object->kind === 'S'
                ? 'grant usage, select, update on sequence '.$schema.'.'.self::quoted($object->name).' to '.$role
                : 'grant select, insert, update, delete on table '.$schema.'.'.self::quoted($object->name).' to '.$role);
        }
        $db->statement('alter default privileges for role current_user in schema '.$schema.' grant select, insert, update, delete on tables to '.$role);
        $db->statement('alter default privileges for role current_user in schema '.$schema.' grant usage, select, update on sequences to '.$role);

        return $skipped;
    }

    /**
     * The setting's value in each connection's open transaction, as this class last set or read it, so a page asks the database once rather than at every
     * Workspaces::current() and nested within(). Keyed by connection object; null is a known empty value. forget() drops it whenever the value could have
     * changed without this class: a new outermost transaction, the outermost commit, any rollback (a rolled-back savepoint restores the old value), and any
     * other statement that names set_config or the setting. Outside a transaction nothing is kept: SET LOCAL there does not last.
     *
     * @var array<int, ?string>
     */
    private static array $known = [];

    private static bool $own = false;

    /** Drops the remembered value for `$db` (ConciergeServiceProvider calls it on transaction events and on a statement that may change the setting). */
    public static function forget(Connection $db): void
    {
        unset(self::$known[spl_object_id($db)]);
    }

    /** Whether a statement that just ran may have changed the setting behind this class's back. */
    public static function touches(string $sql): bool
    {
        $prefix = preg_quote(strtok(self::setting(), '.'), '/');

        return ! self::$own && preg_match('/set_config|\\bset\\s+(local\\s+|session\\s+)?'.$prefix.'\\.|\\breset\\b|\\bdiscard\\b/i', $sql) === 1;
    }

    private static function set(Connection $db, string $value): void
    {
        $key = spl_object_id($db);
        if ($db->transactionLevel() > 0 && array_key_exists($key, self::$known) && self::$known[$key] === ($value === '' ? null : $value)) {
            return;
        }
        // Always a bound parameter, and always `true` (SET LOCAL): never a session-level setting.
        self::$own = true;
        try {
            $db->select('select set_config(?, ?, true)', [self::setting(), $value]);
        } finally {
            self::$own = false;
        }
        if ($db->transactionLevel() > 0) {
            self::$known[$key] = $value === '' ? null : $value;
        }
    }

    private static function read(Connection $db): ?string
    {
        $key = spl_object_id($db);
        if ($db->transactionLevel() > 0 && array_key_exists($key, self::$known)) {
            return self::$known[$key];
        }
        $value = $db->selectOne('select nullif(current_setting(?, true), \'\') as id', [self::setting()])->id;
        $value = $value === null ? null : (string) $value;
        if ($db->transactionLevel() > 0) {
            self::$known[$key] = $value;
        }

        return $value;
    }

    private static function driver(string $connection): ?string
    {
        $driver = config('database.connections.'.$connection.'.driver');

        return is_string($driver) ? $driver : null;
    }

    /** Any catalog name, quoted, for names read from the database rather than given by the app. */
    private static function quoted(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    private static function identifier(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $name) !== 1) {
            throw new InvalidArgumentException('Not a plain identifier: '.$name);
        }

        return '"'.$name.'"';
    }
}
