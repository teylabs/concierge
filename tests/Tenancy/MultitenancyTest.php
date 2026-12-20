<?php

use Illuminate\Bus\Queueable;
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
use Tey\Concierge\Concierge;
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

class TenantAwareNotice extends Notification implements TenantAware {}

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
        $results[] = app(Concierge::class)->inWorkspace($this->workspace, fn () => RecordsWorkspaceJob::dispatch());
    }

    expect($results)->toBe([null, null])
        ->and(array_column(SeenWorkspace::$runs, 'workspace'))->toBe([$this->workspace->id, $this->workspace->id]);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'returned a pending dispatch') && $context['job'] === RecordsWorkspaceJob::class);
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
