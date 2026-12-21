<?php

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Spatie\Multitenancy\Jobs\NotTenantAware;
use Spatie\Multitenancy\Jobs\TenantAware;
use Spatie\Multitenancy\Tasks\TasksCollection;
use Spatie\Permission\PermissionRegistrar;
use Tey\Concierge\Concierge;
use Tey\Concierge\Facades\Concierge as ConciergeFacade;
use Tey\Concierge\Tenancy\Rls;
use Tey\Concierge\Tenancy\RlsQueuedHandler;
use Tey\Concierge\Tenancy\Tasks\FlushFeatureCacheTask;
use Tey\Concierge\Tests\TestCase;
use Workbench\App\Models\TenantWorkspace;

/** What a job saw while it ran: the current tenant, Concierge's current workspace and the RLS transaction's workspace. */
class SeenWorkspace
{
    /** @var list<array{tenant: ?int, workspace: ?int, rls: ?int}> */
    public static array $runs = [];

    public static function record(): void
    {
        self::$runs[] = [
            'tenant' => TenantWorkspace::current()?->getKey(),
            'workspace' => app(Concierge::class)->context()->current()?->getKey(),
            'rls' => Rls::current(),
        ];
    }
}

class RecordsWorkspaceJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
        SeenWorkspace::record();
    }
}

class TenantAwareRecordsWorkspaceJob extends RecordsWorkspaceJob implements TenantAware {}

class NotTenantAwareJob extends RecordsWorkspaceJob implements NotTenantAware {}

/** What a plain job (not tenant-aware, by the default) saw: the tenant, Concierge's workspace and Spatie's permission team. */
class PlainSeesContextJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** @var list<array{tenant: mixed, workspace: mixed, team: mixed}> */
    public static array $seen = [];

    public function handle(): void
    {
        self::$seen[] = [
            'tenant' => TenantWorkspace::current()?->getKey(),
            'workspace' => app(Concierge::class)->context()->current()?->getKey(),
            'team' => app(PermissionRegistrar::class)->getPermissionsTeamId(),
        ];
    }
}

class TenantAwareNotice extends Notification implements TenantAware {}

/** A queueable wrapper of the app's own, mapped in multitenancy.queueable_to_job. */
class WrapsAJob
{
    public function __construct(public object $wrapped) {}

    public function inner(): object
    {
        return $this->wrapped;
    }
}

beforeEach(function () {
    SeenWorkspace::$runs = [];
    $this->workspace = TenantWorkspace::query()->findOrFail(host_workspace('Acme', host_user('owner'))->id);
});

it('makes a workspace the current tenant and Concierge workspace inside inWorkspace, by model or id, and restores none after', function () {
    $concierge = app(Concierge::class);

    $concierge->inWorkspace($this->workspace, fn () => SeenWorkspace::record());
    $concierge->inWorkspace($this->workspace->id, fn () => SeenWorkspace::record());

    $rls = TestCase::usesPostgres() ? $this->workspace->id : null;
    expect(SeenWorkspace::$runs)->toBe([
        ['tenant' => $this->workspace->id, 'workspace' => $this->workspace->id, 'rls' => $rls],
        ['tenant' => $this->workspace->id, 'workspace' => $this->workspace->id, 'rls' => $rls],
    ])
        ->and(TenantWorkspace::current())->toBeNull()
        ->and($concierge->context()->current())->toBeNull();
});

it('refuses an unknown workspace id before switching anything', function () {
    expect(fn () => app(Concierge::class)->inWorkspace(999_999, fn () => SeenWorkspace::record()))
        ->toThrow(ModelNotFoundException::class)
        ->and(SeenWorkspace::$runs)->toBe([])
        ->and(TenantWorkspace::current())->toBeNull();
});

it('dispatches a returned pending dispatch inside the workspace, returns null and warns once per call site', function () {
    Log::spy();

    $results = [];
    foreach ([1, 2] as $ignored) {
        $results[] = app(Concierge::class)->inWorkspace($this->workspace, fn () => TenantAwareRecordsWorkspaceJob::dispatch());
    }
    // Two more sites, through the facade: each is named by its own line, never the facade's.
    $results[] = ConciergeFacade::inWorkspace($this->workspace, fn () => TenantAwareRecordsWorkspaceJob::dispatch());
    $results[] = ConciergeFacade::inWorkspace($this->workspace, fn () => TenantAwareRecordsWorkspaceJob::dispatch());

    expect($results)->toBe([null, null, null, null])
        ->and(array_column(SeenWorkspace::$runs, 'workspace'))->toBe(array_fill(0, 4, $this->workspace->id));
    $sites = [];
    Log::shouldHaveReceived('warning')->times(3)->withArgs(function (string $message, array $context) use (&$sites): bool {
        $sites[] = $context['site'];

        return str_contains($message, 'returned a pending dispatch') && $context['job'] === TenantAwareRecordsWorkspaceJob::class;
    });
    expect(array_map(fn (string $site): string => basename($site), $sites))->each->toStartWith('MultitenancyTest.php:')
        ->and(array_unique($sites))->toHaveCount(3);
});

it('runs a job that is not tenant-aware with no workspace id, even dispatched synchronously inside one', function () {
    app(Concierge::class)->inWorkspace($this->workspace, function () {
        NotTenantAwareJob::dispatchSync();
        SeenWorkspace::record();
    });

    $rls = TestCase::usesPostgres() ? $this->workspace->id : null;
    expect(array_column(SeenWorkspace::$runs, 'rls'))->toBe([null, $rls]);
});

it('runs the queue through RlsQueuedHandler, with a tenant-aware job inside its workspace', function () {
    expect(app(CallQueuedHandler::class))->toBeInstanceOf(RlsQueuedHandler::class);

    app(Concierge::class)->inWorkspace($this->workspace, function () {
        TenantAwareRecordsWorkspaceJob::dispatch();
    });

    expect(SeenWorkspace::$runs)->toBe([[
        'tenant' => $this->workspace->id,
        'workspace' => $this->workspace->id,
        'rls' => TestCase::usesPostgres() ? $this->workspace->id : null,
    ]]);
});

it('decides tenant awareness by spatie\'s rules: interfaces, then the lists, then the default', function () {
    $notice = new SendQueuedNotifications(new Collection, new TenantAwareNotice);

    expect(RlsQueuedHandler::tenantAware(new TenantAwareRecordsWorkspaceJob))->toBeTrue()
        ->and(RlsQueuedHandler::tenantAware(new NotTenantAwareJob))->toBeFalse()
        ->and(RlsQueuedHandler::tenantAware($notice))->toBeTrue()
        ->and(RlsQueuedHandler::tenantAware(new RecordsWorkspaceJob))->toBeFalse();

    config()->set('multitenancy.tenant_aware_jobs', [RecordsWorkspaceJob::class]);
    expect(RlsQueuedHandler::tenantAware(new RecordsWorkspaceJob))->toBeTrue();

    config()->set('multitenancy.queueable_to_job', [WrapsAJob::class => 'inner']);
    expect(RlsQueuedHandler::tenantAware(new WrapsAJob(new TenantAwareRecordsWorkspaceJob)))->toBeTrue()
        ->and(RlsQueuedHandler::tenantAware(new WrapsAJob(new NotTenantAwareJob)))->toBeFalse();

    config()->set('multitenancy.tenant_aware_jobs', []);
    config()->set('multitenancy.queues_are_tenant_aware_by_default', true);
    config()->set('multitenancy.not_tenant_aware_jobs', [RecordsWorkspaceJob::class]);
    expect(RlsQueuedHandler::tenantAware(new RecordsWorkspaceJob))->toBeFalse()
        ->and(RlsQueuedHandler::tenantAware(new TenantAwareNotice))->toBeTrue()
        ->and(RlsQueuedHandler::tenantAware(new NotTenantAwareJob))->toBeFalse();
});

it('flushes Pennant on a tenant switch only for a store with a backend', function () {
    config()->set('pennant.default', 'array');
    config()->set('pennant.stores.array', ['driver' => 'array']);
    expect(FlushFeatureCacheTask::flushes())->toBeFalse();

    config()->set('pennant.default', 'database');
    config()->set('pennant.stores.database', ['driver' => 'database']);
    expect(FlushFeatureCacheTask::flushes())->toBeTrue();
});

it('runs a plain sync job inside inWorkspace with no tenant, workspace or team, and restores all three after', function () {
    PlainSeesContextJob::$seen = [];

    $after = app(Concierge::class)->inWorkspace($this->workspace, function () {
        PlainSeesContextJob::dispatchSync();

        return [TenantWorkspace::current()?->getKey(), app(Concierge::class)->context()->current()?->getKey(), app(PermissionRegistrar::class)->getPermissionsTeamId()];
    });

    expect(PlainSeesContextJob::$seen)->toBe([['tenant' => null, 'workspace' => null, 'team' => null]])
        ->and($after)->toBe([$this->workspace->id, $this->workspace->id, $this->workspace->id])
        ->and(app(Concierge::class)->context()->current())->toBeNull()
        ->and(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBeNull();
});

it('fails a tenant-aware job closed when Spatie has no current tenant, even with a context left over', function () {
    if (! TestCase::usesPostgres()) {
        $this->markTestSkipped('RlsQueuedHandler checks the workspace only with RLS on (CONCIERGE_TEST_DB=pgsql).');
    }
    $handler = app(RlsQueuedHandler::class);
    $run = (new ReflectionMethod($handler, 'dispatchThroughMiddleware'))->getClosure($handler);
    $job = Mockery::mock(Job::class);

    expect(fn () => app(Concierge::class)->context()->run($this->workspace, fn () => $run($job, new TenantAwareRecordsWorkspaceJob)))
        ->toThrow(RuntimeException::class, 'rls_workspace_required')
        ->and(SeenWorkspace::$runs)->toBe([]);
});

it('runs a tenant-aware job in Concierge\'s context when there is no Spatie tenant model', function () {
    if (! TestCase::usesPostgres()) {
        $this->markTestSkipped('RlsQueuedHandler checks the workspace only with RLS on (CONCIERGE_TEST_DB=pgsql).');
    }
    config()->set('multitenancy.tenant_model', null);
    $handler = app(RlsQueuedHandler::class);
    $run = (new ReflectionMethod($handler, 'dispatchThroughMiddleware'))->getClosure($handler);
    $job = Mockery::mock(Job::class)->shouldIgnoreMissing();

    app(Concierge::class)->context()->run($this->workspace, fn () => $run($job, new TenantAwareRecordsWorkspaceJob));

    expect(SeenWorkspace::$runs)->toBe([['tenant' => null, 'workspace' => $this->workspace->id, 'rls' => $this->workspace->id]]);
});

it('enters the workspace itself when Concierge\'s switch task is not configured', function () {
    config()->set('multitenancy.switch_tenant_tasks', []);
    app()->forgetInstance(TasksCollection::class);

    app(Concierge::class)->inWorkspace($this->workspace, fn () => SeenWorkspace::record());

    expect(array_column(SeenWorkspace::$runs, 'workspace'))->toBe([$this->workspace->id])
        ->and(app(Concierge::class)->context()->current())->toBeNull();
});
