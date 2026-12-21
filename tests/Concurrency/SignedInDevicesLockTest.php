<?php

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tey\Concierge\Devices\SignedInDevices;
use Tey\Concierge\Tests\TestCase;

beforeEach(function () {
    if (! TestCase::usesPostgres()) {
        $this->markTestSkipped('Row locks are PostgreSQL evidence (CONCIERGE_TEST_DB=pgsql); SQLite runs one write transaction at a time.');
    }
});

// Giving a session a row (track), signing a device out (signOut, which may save a cycled remember-me token) and ending a person's sessions
// (endAll) each lock the person's user row first, so they never interleave or deadlock.
// Another transaction holds that lock here (an endAll or a deletion part way): each waits on it before it reads or writes anything.
it('waits on the person\'s user row before tracking, signing out or ending their devices', function () {
    $locked = host_user('locked');
    $remembered = SignedInDevices::track(Request::create('/'), bin2hex(random_bytes(20)), $locked->id, true);
    config()->set('database.connections.peer', config('database.connections.pgsql'));
    $peer = DB::connection('peer');
    $peer->beginTransaction();
    $peer->table('users')->where('id', $locked->id)->lockForUpdate()->first();
    DB::statement("set lock_timeout = '300ms'");
    $waited = [];

    try {
        foreach ([
            'track' => fn () => SignedInDevices::track(Request::create('/'), bin2hex(random_bytes(20)), $locked->id, false),
            'signOut' => fn () => SignedInDevices::signOut($locked, $remembered, null),
            'endAll' => fn () => SignedInDevices::endAll($locked),
        ] as $what => $call) {
            try {
                $call();
                $waited[$what] = false;
            } catch (QueryException $e) {
                // The statement that waited is the lock itself, before anything is read or written.
                $waited[$what] = $e->getCode() === '55P03' && str_contains($e->getSql(), 'from "users"') && str_ends_with($e->getSql(), 'for update');
            }
        }
    } finally {
        $peer->rollBack();
        DB::statement('set lock_timeout = 0');
    }

    expect($waited)->toBe(['track' => true, 'signOut' => true, 'endAll' => true])
        ->and(DB::table('signed_in_devices')->pluck('id')->all())->toBe([$remembered]);
});
