<?php

use Illuminate\Support\Facades\DB;
use Tey\Concierge\Tenancy\Rls;
use Tey\Concierge\Tests\TestCase;

// App-wide mode on real PostgreSQL: the invitations table carries a (null) workspace_id but is Concierge's own, so a fresh install passes.
beforeEach(function () {
    if (! TestCase::usesPostgres()) {
        $this->markTestSkipped('Row-level security needs PostgreSQL (CONCIERGE_TEST_DB=pgsql).');
    }

    config()->set('concierge.tenancy.rls.enabled', true);
    config()->set('concierge.tenancy.rls.connection', 'runtime');
    config()->set('database.connections.runtime', array_merge(config('database.connections.pgsql'), ['username' => 'concierge_rls_app_probe', 'password' => 'probe-secret']));
    Rls::grantRuntimeRole('concierge_rls_app_probe', 'probe-secret', DB::connection('pgsql'));
});

afterEach(function () {
    if (! TestCase::usesPostgres()) {
        return;
    }
    DB::disconnect('runtime');
    DB::connection('pgsql')->statement('drop owned by concierge_rls_app_probe');
    DB::connection('pgsql')->statement('drop role if exists concierge_rls_app_probe');
});

it('is ready on a fresh app-wide install with nothing excepted', function () {
    config()->set('concierge.tenancy.rls.except', []);
    expect(Rls::unprotected('runtime'))->toBe(['documents']);

    Rls::protect('documents');

    $this->artisan('concierge:rls:check', ['--require' => true, '--json' => true])
        ->expectsOutputToContain('"outcome": "ready"')->assertSuccessful();
});
