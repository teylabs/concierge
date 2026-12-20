<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tey\Concierge\Tenancy\Rls;
use Tey\Concierge\Tests\TestCase;
use Workbench\App\Models\User;

// Real PostgreSQL only, as in RlsTest: the trigger and policies are the database's, and the suite's superuser login bypasses the policies,
// so the app side connects as a runtime role.
const STAMP_ROLE = 'concierge_stamp_probe';
const STAMP_TABLE = 'stamp_probe_media';

beforeEach(function () {
    if (! TestCase::usesPostgres()) {
        $this->markTestSkipped('Row-level security needs PostgreSQL (CONCIERGE_TEST_DB=pgsql).');
    }

    config()->set('concierge.tenancy.rls.connection', 'runtime');
    config()->set('concierge.tenancy.rls.admin_connection', 'pgsql');
    config()->set('database.connections.runtime', array_merge(config('database.connections.pgsql'), ['username' => STAMP_ROLE, 'password' => 'probe-secret']));

    $admin = DB::connection('pgsql');
    $admin->statement('drop table if exists '.STAMP_TABLE);
    $admin->statement('create table '.STAMP_TABLE.' (id bigserial primary key, model_type varchar(255), name text not null)');
    Rls::grantRuntimeRole(STAMP_ROLE, 'probe-secret', $admin);
    $this->runtime = DB::connection('runtime');
    $this->insert = fn (string $name, ?string $type = 'job') => $this->runtime->table(STAMP_TABLE)->insert(['model_type' => $type, 'name' => $name]);
    $this->names = fn (): array => $this->runtime->table(STAMP_TABLE)->orderBy('id')->pluck('name')->all();
});

afterEach(function () {
    if (! TestCase::usesPostgres()) {
        return;
    }
    DB::disconnect('runtime');
    $admin = DB::connection('pgsql');
    $admin->statement('drop table if exists '.STAMP_TABLE);
    $admin->statement('drop owned by '.STAMP_ROLE);
    $admin->statement('drop role if exists '.STAMP_ROLE);
});

it('stamps every row with the transaction\'s workspace and refuses one written outside a workspace', function () {
    Rls::stamp(STAMP_TABLE);

    Rls::within(1, fn () => ($this->insert)('alpha'));
    Rls::within(2, fn () => ($this->insert)('beta', null));

    expect(DB::connection('pgsql')->table(STAMP_TABLE)->orderBy('id')->pluck('workspace_id')->all())->toBe([1, 2])
        ->and(Rls::within(1, $this->names))->toBe(['alpha'])
        ->and(Rls::within(2, $this->names))->toBe(['beta'])
        ->and(($this->names)())->toBe([])
        ->and(Rls::unprotected('runtime'))->not->toContain(STAMP_TABLE);

    expect(fn () => ($this->insert)('stray'))->toThrow(QueryException::class, 'workspace_required');
    expect(fn () => Rls::within(1, fn () => $this->runtime->table(STAMP_TABLE)->insert(['model_type' => 'job', 'name' => 'smuggled', 'workspace_id' => 2])))
        ->toThrow(QueryException::class);
});

it('leaves shared types unstamped and visible to every workspace, and still refuses any other row without one', function () {
    Rls::stamp(STAMP_TABLE, shared: [null, 'user']);

    ($this->insert)('avatar', 'user');
    ($this->insert)('note', null);
    Rls::within(1, fn () => ($this->insert)('report'));
    Rls::within(1, fn () => ($this->insert)('headshot', 'user'));

    expect(DB::connection('pgsql')->table(STAMP_TABLE)->orderBy('id')->pluck('workspace_id', 'name')->all())
        ->toBe(['avatar' => null, 'note' => null, 'report' => 1, 'headshot' => null])
        ->and(Rls::within(1, $this->names))->toBe(['avatar', 'note', 'report', 'headshot'])
        ->and(Rls::within(2, $this->names))->toBe(['avatar', 'note', 'headshot'])
        ->and(($this->names)())->toBe(['avatar', 'note', 'headshot']);

    expect(fn () => ($this->insert)('stray'))->toThrow(QueryException::class, 'workspace_required');
});

it('shows a row stamped before it existed to no workspace unless its type is shared', function () {
    DB::connection('pgsql')->table(STAMP_TABLE)->insert([['model_type' => 'job', 'name' => 'old report'], ['model_type' => 'user', 'name' => 'old avatar']]);

    Rls::stamp(STAMP_TABLE, shared: ['user']);

    expect(Rls::within(1, $this->names))->toBe(['old avatar'])
        ->and(($this->names)())->toBe(['old avatar']);

    DB::connection('pgsql')->table(STAMP_TABLE)->where('name', 'old report')->update(['workspace_id' => 1]);
    expect(Rls::within(1, $this->names))->toBe(['old report', 'old avatar'])
        ->and(Rls::within(2, $this->names))->toBe(['old avatar']);
});

it('with fill off, refuses a row the app wrote without a workspace instead of taking the transaction\'s', function () {
    Rls::stamp(STAMP_TABLE, shared: ['user'], fill: false);

    // The app could not see the owning record, so it wrote no workspace: refused, even inside a workspace.
    expect(fn () => Rls::within(1, fn () => ($this->insert)('stray')))->toThrow(QueryException::class, 'workspace_required');
    Rls::within(1, fn () => $this->runtime->table(STAMP_TABLE)->insert(['model_type' => 'job', 'name' => 'stamped', 'workspace_id' => 1]));
    ($this->insert)('avatar', 'user');

    expect(Rls::within(1, $this->names))->toBe(['stamped', 'avatar']);
});

it('is idempotent, and unstamp() removes the trigger and policy but keeps the column', function () {
    Rls::stamp(STAMP_TABLE);
    Rls::stamp(STAMP_TABLE);
    Rls::unstamp(STAMP_TABLE);

    ($this->insert)('free');

    expect(($this->names)())->toBe(['free'])
        ->and(DB::connection('pgsql')->getSchemaBuilder()->hasColumn(STAMP_TABLE, 'workspace_id'))->toBeTrue();
});

it('fails the readiness check while a tenant table has no workspace_id column', function () {
    config()->set('concierge.tenancy.rls.tenant_tables', [STAMP_TABLE => ['type_column' => 'model_type'], 'not_created_yet' => []]);
    $problem = 'tenant tables without a workspace_id column: '.STAMP_TABLE.' (stamp them with Rls::stamp() in a migration, or remove them from concierge.tenancy.rls.tenant_tables)';

    expect(Rls::problems())->toContain($problem);

    Rls::stamp(STAMP_TABLE);

    expect(Rls::problems())->not->toContain($problem)
        ->and(implode("\n", Rls::problems()))->not->toContain(STAMP_TABLE);
});

it('stamps media and activity_log in Concierge\'s migration when they exist, with the user model\'s rows shared', function () {
    $admin = DB::connection('pgsql');
    $admin->statement('create table media (id bigserial primary key, model_type varchar(255), model_id bigint)');
    $admin->statement('create table activity_log (id bigserial primary key, subject_type varchar(255), description text)');
    Rls::grantRuntimeRole(STAMP_ROLE, null, $admin);

    (require __DIR__.'/../../database/migrations/stamp_tenant_tables.php')->up();

    $user = (new User)->getMorphClass();
    $this->runtime->table('media')->insert(['model_type' => $user, 'model_id' => 1]);
    $this->runtime->table('activity_log')->insert(['subject_type' => null, 'description' => 'signed_in']);
    Rls::within(3, fn () => $this->runtime->table('activity_log')->insert(['subject_type' => 'job', 'description' => 'created']));

    expect($admin->table('media')->pluck('workspace_id')->all())->toBe([null])
        ->and($admin->table('activity_log')->orderBy('id')->pluck('workspace_id')->all())->toBe([null, 3])
        ->and(Rls::unprotected('runtime'))->not->toContain('media')->not->toContain('activity_log');
    expect(fn () => $this->runtime->table('media')->insert(['model_type' => 'job', 'model_id' => 1]))->toThrow(QueryException::class, 'workspace_required');
});
