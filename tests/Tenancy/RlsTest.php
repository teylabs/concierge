<?php

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Multitenancy\Jobs\TenantAware;
use Tey\Concierge\Concierge;
use Tey\Concierge\Models\Invitation;
use Tey\Concierge\Tenancy\Rls;
use Tey\Concierge\Tenancy\RlsQueuedHandler;
use Tey\Concierge\Tests\TestCase;
use Workbench\App\Models\Workspace;

// Real PostgreSQL only: the policies are enforced by the database, and a superuser (the suite's login) bypasses them,
// so the app side connects as a runtime role made by Rls::grantRuntimeRole().
const RLS_ROLE = 'concierge_rls_probe';
const RLS_TABLE = 'rls_probe_notes';

/** A workspace record on the protected probe table, read as the runtime role. */
class RlsProbeNote extends Model
{
    protected $table = RLS_TABLE;

    protected $connection = 'runtime';
}

/** A queued job that carries a protected record, as SerializesModels stores it: by key, read again when the job is restored. */
class CarriesProbeNote implements ShouldQueue
{
    use SerializesModels;

    public function __construct(public RlsProbeNote $note) {}
}

/** The same, run through the queue as a tenant-aware job: Spatie makes its tenant current, then the job is restored and handled. */
class ReadsProbeNote implements ShouldQueue, TenantAware
{
    use Dispatchable, Queueable, SerializesModels;

    public static ?string $read = null;

    public function __construct(public RlsProbeNote $note) {}

    public function handle(): void
    {
        self::$read = $this->note->body;
    }
}

class ReadsEncryptedProbeNote extends ReadsProbeNote implements ShouldBeEncrypted {}

beforeEach(function () {
    if (! TestCase::usesPostgres()) {
        $this->markTestSkipped('Row-level security needs PostgreSQL (CONCIERGE_TEST_DB=pgsql).');
    }

    config()->set('concierge.tenancy.rls.enabled', true);
    config()->set('concierge.tenancy.rls.connection', 'runtime');
    config()->set('database.connections.runtime', array_merge(config('database.connections.pgsql'), ['username' => RLS_ROLE, 'password' => 'probe-secret']));

    $admin = DB::connection('pgsql');
    $admin->statement('drop table if exists '.RLS_TABLE);
    $admin->statement('create table '.RLS_TABLE.' (id bigserial primary key, workspace_id bigint not null, body text not null)');
    Rls::grantRuntimeRole(RLS_ROLE, 'probe-secret', $admin);
    $admin->table(RLS_TABLE)->insert([['workspace_id' => 1, 'body' => 'alpha'], ['workspace_id' => 2, 'body' => 'beta']]);
});

afterEach(function () {
    if (! TestCase::usesPostgres()) {
        return;
    }
    DB::disconnect('runtime');
    $admin = DB::connection('pgsql');
    $admin->statement('drop table if exists '.RLS_TABLE);
    $admin->statement('drop owned by '.RLS_ROLE);
    $admin->statement('drop role if exists '.RLS_ROLE);
});

it('shows and accepts only the workspace the transaction carries, and nothing without one', function () {
    expect(Rls::unprotected('runtime'))->toContain(RLS_TABLE);
    Rls::protect(RLS_TABLE);
    expect(Rls::unprotected('runtime'))->not->toContain(RLS_TABLE);

    $runtime = DB::connection('runtime');
    $bodies = fn (): array => $runtime->table(RLS_TABLE)->orderBy('id')->pluck('body')->all();

    expect($bodies())->toBe([])
        ->and(Rls::within(1, $bodies))->toBe(['alpha'])
        ->and(Rls::within(2, $bodies))->toBe(['beta']);

    // Nested: the inner workspace applies only inside, and the outer one comes back after.
    expect(Rls::within(1, fn (): array => [Rls::within(2, $bodies), Rls::current(), $bodies()]))->toBe([['beta'], 1, ['alpha']]);

    // The id is SET LOCAL: once the transaction ends, it is gone.
    expect(Rls::current())->toBeNull();

    expect(fn () => Rls::within(1, fn () => $runtime->table(RLS_TABLE)->insert(['workspace_id' => 2, 'body' => 'smuggled'])))
        ->toThrow(QueryException::class);
    expect(DB::connection('pgsql')->table(RLS_TABLE)->where('body', 'smuggled')->exists())->toBeFalse();
});

it('protects on the admin connection when the app defaults to the runtime role', function () {
    config()->set('database.default', 'runtime');
    config()->set('concierge.tenancy.rls.admin_connection', 'pgsql');

    Rls::protect(RLS_TABLE);

    expect(Rls::unprotected('runtime'))->not->toContain(RLS_TABLE);
    config()->set('database.default', 'pgsql');
});

it('reports a runtime role that would bypass the policies, and passes the shaped one', function () {
    Rls::protect(RLS_TABLE);
    config()->set('concierge.tenancy.rls.connection', 'pgsql');
    expect(implode("\n", Rls::problems()))->toContain('is a superuser');

    config()->set('concierge.tenancy.rls.connection', 'runtime');
    expect(array_filter(Rls::problems(), fn (string $problem): bool => str_contains($problem, RLS_ROLE)))->toBe([]);
});

it('runs a job-style callback inside the workspace with its id in the transaction', function () {
    Rls::protect(RLS_TABLE);
    $workspace = (new Workspace)->forceFill(['id' => 2]);

    $seen = app(Concierge::class)->inWorkspace($workspace, fn (): array => [
        app(Concierge::class)->context()->current()?->getKey(),
        DB::connection('runtime')->table(RLS_TABLE)->pluck('body')->all(),
    ]);

    expect($seen)->toBe([2, ['beta']]);
});

it('runs a concierge.workspace route inside the current workspace\'s RLS transaction', function () {
    Rls::protect(RLS_TABLE);
    $owner = host_user('owner');
    $acme = host_workspace('Acme', $owner);
    $globex = host_workspace('Globex', host_user('globex-owner'));
    DB::connection('pgsql')->table(RLS_TABLE)->delete();
    DB::connection('pgsql')->table(RLS_TABLE)->insert([['workspace_id' => $acme->id, 'body' => 'acme'], ['workspace_id' => $globex->id, 'body' => 'globex']]);
    Route::middleware(['web', 'auth', 'concierge.workspace'])->get('/_notes', fn () => DB::connection('runtime')->table(RLS_TABLE)->pluck('body')->all());

    $this->actingAs($owner)->get('/_notes')->assertExactJson(['acme']);
});

it('previews the runtime role with --dry-run, then makes it', function () {
    DB::connection('pgsql')->statement('drop role if exists concierge_rls_made');
    putenv('CONCIERGE_RLS_MADE_PASSWORD=made-secret');

    $this->artisan('concierge:rls:role', ['role' => 'concierge_rls_made', '--password-env' => 'CONCIERGE_RLS_MADE_PASSWORD', '--dry-run' => true, '--json' => true])
        ->expectsOutputToContain('"outcome": "would_create"')->assertSuccessful();
    expect(DB::connection('pgsql')->selectOne("select 1 from pg_roles where rolname = 'concierge_rls_made'"))->toBeNull();

    $this->artisan('concierge:rls:role', ['role' => 'concierge_rls_made', '--password-env' => 'CONCIERGE_RLS_MADE_PASSWORD', '--json' => true])
        ->expectsOutputToContain('"outcome": "created"')->assertSuccessful();
    expect(DB::connection('pgsql')->selectOne("select rolbypassrls from pg_roles where rolname = 'concierge_rls_made'")?->rolbypassrls)->toBeFalse();

    $this->artisan('concierge:rls:role', ['role' => 'concierge_rls_made', '--password-env' => 'CONCIERGE_RLS_MADE_PASSWORD', '--dry-run' => true, '--json' => true])
        ->expectsOutputToContain('"outcome": "would_update"')->assertSuccessful();

    DB::connection('pgsql')->statement('drop owned by concierge_rls_made');
    DB::connection('pgsql')->statement('drop role concierge_rls_made');
    putenv('CONCIERGE_RLS_MADE_PASSWORD');
});

it('passes the readiness check only for a runtime role that cannot bypass RLS', function () {
    Rls::protect(RLS_TABLE);
    config()->set('concierge.tenancy.rls.except', array_values(array_diff(Rls::unprotected('runtime'), [RLS_TABLE])));

    $this->artisan('concierge:rls:check', ['--json' => true])
        ->expectsOutputToContain('"outcome": "ready"')->expectsOutputToContain('"role": "'.RLS_ROLE.'"')->assertSuccessful();

    config()->set('concierge.tenancy.rls.connection', 'pgsql');
    $this->artisan('concierge:rls:check')->expectsOutputToContain('is a superuser')->assertFailed();

    config()->set('concierge.tenancy.rls.connection', 'runtime');
    DB::connection('pgsql')->statement('alter table '.RLS_TABLE.' owner to '.RLS_ROLE);
    $this->artisan('concierge:rls:check')->expectsOutputToContain('owns '.RLS_TABLE)->assertFailed();
    DB::connection('pgsql')->statement('alter table '.RLS_TABLE.' owner to current_user');
});

it('sets up the runtime role from an owner that is not a superuser, as on a managed host', function () {
    $admin = DB::connection('pgsql');
    $admin->statement('drop role if exists concierge_rls_owner');
    $admin->statement("create role concierge_rls_owner login createrole password 'owner-secret'");
    $admin->statement('grant create on schema public to concierge_rls_owner');
    $admin->statement('alter table '.RLS_TABLE.' owner to concierge_rls_owner');
    // A view the owner made, and another role's table it may only pass SELECT on: the view is granted, the table is skipped, nothing throws.
    $admin->statement('create view rls_probe_view as select id from '.RLS_TABLE);
    $admin->statement('alter view rls_probe_view owner to concierge_rls_owner');
    $admin->statement('create table "rls-probe-other" (id int)');
    $admin->statement('grant select on "rls-probe-other" to concierge_rls_owner with grant option');
    $admin->statement('drop owned by '.RLS_ROLE);
    $admin->statement('drop role '.RLS_ROLE);
    config()->set('database.connections.owner', array_merge(config('database.connections.pgsql'), ['username' => 'concierge_rls_owner', 'password' => 'owner-secret']));
    config()->set('concierge.tenancy.rls.admin_connection', 'owner');
    config()->set('concierge.tenancy.rls.except', array_values(array_diff(Rls::unprotected('pgsql'), [RLS_TABLE])));
    putenv('CONCIERGE_RLS_PROBE_PASSWORD=probe-secret');

    try {
        Rls::protect(RLS_TABLE);
        // The suite's other tables belong to the superuser, as an injected owner's might on a managed host: they are named, not fatal.
        $this->artisan('concierge:rls:role', ['role' => RLS_ROLE, '--password-env' => 'CONCIERGE_RLS_PROBE_PASSWORD'])
            ->expectsOutputToContain('may not grant')->assertSuccessful();
        $this->artisan('concierge:rls:check')->expectsOutputToContain('lacks SELECT, INSERT, UPDATE and DELETE')->assertFailed();

        expect(DB::connection('runtime')->select('select id from rls_probe_view'))->toBe([])
            ->and($admin->selectOne("select has_table_privilege('".RLS_ROLE."', '\"rls-probe-other\"', 'select') as granted")->granted)->toBeFalse();

        // Run again as their owner, as the warning says.
        Rls::grantExisting(RLS_ROLE, $admin);
        DB::purge('runtime');

        $this->artisan('concierge:rls:check', ['--json' => true])->expectsOutputToContain('"outcome": "ready"')->assertSuccessful();
        expect(Rls::within(1, fn (): array => DB::connection('runtime')->table(RLS_TABLE)->pluck('body')->all()))->toBe(['alpha']);
    } finally {
        DB::disconnect('owner');
        DB::disconnect('runtime');
        putenv('CONCIERGE_RLS_PROBE_PASSWORD');
        $admin->statement('drop view if exists rls_probe_view');
        $admin->statement('drop table if exists "rls-probe-other"');
        $admin->statement('alter table '.RLS_TABLE.' owner to current_user');
        $admin->statement('drop owned by concierge_rls_owner');
        $admin->statement('drop role concierge_rls_owner');
    }
});

it('is ready on a fresh workspace install with nothing excepted: Concierge\'s and Spatie\'s own tables are never reported', function () {
    config()->set('concierge.tenancy.rls.except', []);
    expect(Rls::unprotected('runtime'))->toEqualCanonicalizing(['documents', RLS_TABLE]);

    // Only the app's own workspace tables need protecting.
    Rls::protect(RLS_TABLE);
    Rls::protect('documents');

    $this->artisan('concierge:rls:check', ['--require' => true, '--json' => true])
        ->expectsOutputToContain('"outcome": "ready"')->assertSuccessful();
});

it('leaves out Concierge\'s and Spatie\'s tables under their configured names, not the default ones', function () {
    $admin = DB::connection('pgsql');
    $admin->statement('create table acme_invitations (id bigserial primary key, workspace_id bigint)');
    $admin->statement('create table acme_roles (id bigserial primary key, workspace_id bigint)');
    config()->set('concierge.models.invitation', get_class(new class extends Invitation
    {
        protected $table = 'acme_invitations';
    }));
    config()->set('permission.table_names.roles', 'acme_roles');
    config()->set('concierge.tenancy.rls.except', []);

    try {
        expect(Rls::unprotected('pgsql'))->not->toContain('acme_invitations')->not->toContain('acme_roles')
            ->toContain('member_invitations')->toContain('roles');
    } finally {
        $admin->statement('drop table acme_invitations');
        $admin->statement('drop table acme_roles');
    }
});

it('binds a route model on a protected table inside concierge.workspace, so its own workspace finds it and another does not', function () {
    Rls::protect(RLS_TABLE);
    $owner = host_user('owner');
    $acme = host_workspace('Acme', $owner);
    $globex = host_workspace('Globex', host_user('globex-owner'));
    $admin = DB::connection('pgsql');
    $admin->table(RLS_TABLE)->delete();
    $ours = $admin->table(RLS_TABLE)->insertGetId(['workspace_id' => $acme->id, 'body' => 'acme']);
    $theirs = $admin->table(RLS_TABLE)->insertGetId(['workspace_id' => $globex->id, 'body' => 'globex']);
    Route::middleware(['web', 'auth', 'concierge.workspace'])->get('/_notes/{note}', fn (RlsProbeNote $note) => $note->body);

    $this->actingAs($owner)->get('/_notes/'.$ours)->assertOk()->assertSee('acme');
    $this->get('/_notes/'.$theirs)->assertNotFound();
});

it('restores a queued job\'s protected models inside its workspace', function () {
    config()->set('multitenancy.tenant_model', null);
    Rls::protect(RLS_TABLE);
    $workspace = host_workspace('Acme', host_user('owner'));
    $id = DB::connection('pgsql')->table(RLS_TABLE)->insertGetId(['workspace_id' => $workspace->id, 'body' => 'carried']);
    $data = ['command' => serialize(new CarriesProbeNote(Rls::within($workspace->id, fn () => RlsProbeNote::query()->findOrFail($id))))];
    $handler = app(RlsQueuedHandler::class);
    $restore = (new ReflectionMethod($handler, 'getCommand'))->getClosure($handler);

    expect(fn () => $restore($data))->toThrow(ModelNotFoundException::class)
        ->and(app(Concierge::class)->context()->run($workspace, fn () => $restore($data))->note->body)->toBe('carried');
});

it('restores a tenant-aware job\'s protected models in the tenant Spatie made current', function (string $job) {
    Rls::protect(RLS_TABLE);
    $workspace = host_workspace('Acme', host_user('owner'));
    $id = DB::connection('pgsql')->table(RLS_TABLE)->insertGetId(['workspace_id' => $workspace->id, 'body' => 'carried']);
    $note = Rls::within($workspace->id, fn () => RlsProbeNote::query()->findOrFail($id));
    ReadsProbeNote::$read = null;

    // As a dispatch from inside the workspace leaves it in the payload, with no RLS transaction around the worker.
    Context::add(config('multitenancy.current_tenant_context_key'), $workspace->id);
    $job::dispatchSync($note);

    expect(ReadsProbeNote::$read)->toBe('carried');
})->with([ReadsProbeNote::class, ReadsEncryptedProbeNote::class]);
