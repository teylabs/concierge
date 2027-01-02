<?php

// Signed-in devices over HTTP, ported from the kit's SignedInDevicesCheck: each request a fresh one in the same process (guards, the session
// store and scoped instances forgotten between requests, as a long-lived worker runs them), several browsers as cookie jars, and a sign-in that
// regenerates the session after Login, as Fortify's does. Session drivers: file (the default here), database, memcached on a file cache store
// (the cache-based handler redis, memcached and dynamodb share) and cookie.

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tey\Concierge\Concierge;
use Tey\Concierge\Devices\DeviceSignOut;
use Tey\Concierge\Devices\SignedInDevices;
use Tey\Concierge\Exceptions\UnsupportedConfiguration;
use Tey\Concierge\Http\Middleware\TrackSignedInDevice;
use Tey\Concierge\Models\SignedInDevice;
use Tey\Concierge\Notifications\SecurityNoticeNotification;
use Workbench\App\Models\User;

require_once __DIR__.'/../Support/Devices.php';

beforeEach(function () {
    Carbon::setTestNow(Carbon::now()->startOfSecond());
    device_routes();
});

afterEach(fn () => Carbon::setTestNow());

// ── Sign-in ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

it('writes one row at the end of a sign-in, keyed by the final session id', function () {
    $ada = host_user('ada');
    $mac = new DeviceBrowser;
    device_send($mac, 'GET', '/_probe');
    $before = $mac->session();

    $queries = device_queries(fn () => device_sign_in($mac, $ada));
    $final = $mac->session();
    $row = device_rows($ada)->sole();

    // One insert and one select at the end of the request: a row written in the Login listener, under the id before the regenerate, would have to move.
    expect(array_map(fn (string $sql): string => strtok(strtolower(ltrim($sql)), ' '), $queries))->toBe(['insert', 'select'])
        ->and($before)->not->toBe('')->not->toBe($final)
        ->and($row->session_hash)->toBe(SignedInDevices::hash($final))
        ->and(device_row($before))->toBeNull()
        ->and([$row->browser, $row->platform, $row->ip_prefix, (bool) $row->remembered, $row->country])->toBe(['Chrome', 'macOS', '203.0.113.0/24', false, null]);

    // The raw IP, the user agent (or its version) and the session id appear in no column; the session id is stored encrypted.
    $values = implode("\n", array_map('strval', (array) $row));
    expect($values)->not->toContain('203.0.113.77')->not->toContain(DEVICE_MAC)->not->toContain('130.0')->not->toContain($final)
        ->and(Crypt::decryptString($row->session_id))->toBe($final);
});

it('keeps an IPv6 address as its /48, marks a remember-me sign-in, and stores a country only from Cloudflare\'s header when named', function () {
    $ada = host_user('ada');
    $phone = new DeviceBrowser(DEVICE_IPHONE, '2001:db8:abcd:12:34::1', ['CF-IPCountry' => 'CA']);
    $row = device_row(device_sign_in($phone, $ada, remember: true));

    expect([$row->browser, $row->platform, $row->ip_prefix, (bool) $row->remembered, $row->country])->toBe(['Safari', 'iOS', '2001:db8:abcd::/48', true, null]);

    config()->set('concierge.devices.country_header', 'CF-IPCountry');
    $countries = [];
    foreach (['NL', 'XX', 'nl', 'NLD'] as $code) {
        $countries[$code] = device_row(device_sign_in(new DeviceBrowser(DEVICE_WINDOWS, '198.51.100.20', ['CF-IPCountry' => $code]), $ada))->country;
    }

    expect($countries)->toBe(['NL' => 'NL', 'XX' => null, 'nl' => null, 'NLD' => null])
        ->and(SignedInDevices::ipPrefix('::ffff:192.0.2.130'))->toBe('192.0.2.0/24')
        ->and(SignedInDevices::ipPrefix('not an ip'))->toBeNull()
        ->and(SignedInDevices::ipPrefix(null))->toBeNull();
});

// ── Configuration fails closed ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

it('refuses a devices block it cannot honour', function (array $bad) {
    config()->set('concierge.devices', $bad + ['enabled' => true, 'touch_minutes' => 5, 'country_header' => null, 'store' => null]);

    expect(fn () => SignedInDevices::validate())->toThrow(UnsupportedConfiguration::class, 'concierge.devices');
})->with([
    'another header' => [['country_header' => 'X-Country']],
    'no minutes' => [['touch_minutes' => 0]],
    'minutes as text' => [['touch_minutes' => '5']],
    'an unknown key' => [['sweep' => true]],
    'enabled as text' => [['enabled' => 'yes']],
    'an empty store' => [['store' => '']],
    'a store that is not a name' => [['store' => 5]],
    'an unknown store' => [['store' => 'nope']],
]);

it('reports an unknown store outside local and testing and keeps the marks in the default store', function () {
    Exceptions::fake();
    app()->instance('env', 'production');
    config()->set('concierge.devices.store', 'nope');

    SignedInDevices::validate();

    expect(config('concierge.devices.store'))->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'the default store'));

    // After the fallback a revocation read goes to the default store: a mark there is found, and none where there is none.
    $marked = bin2hex(random_bytes(20));
    Cache::store('array')->put(device_marker($marked), true, 60);
    expect(SignedInDevices::revoked($marked))->toBeTrue()
        ->and(SignedInDevices::revoked(bin2hex(random_bytes(20))))->toBeFalse();
});

it('leaves a revocation read to the row when the store is down, and reports it without the session id', function () {
    Exceptions::fake();
    config()->set('concierge.devices.store', 'down');
    $id = bin2hex(random_bytes(20));

    expect(SignedInDevices::revoked($id))->toBeNull()
        ->and($this->down->calls)->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'could not read the cache store (RuntimeException)') && ! str_contains($e->getMessage(), $id));
});

// ── Zero queries ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

it('runs no query against the table on a page inside N minutes, and one update at N minutes', function () {
    $desk = new DeviceBrowser;
    device_sign_in($desk, host_user('zara'));
    $signedAt = Carbon::now();

    $queries = device_queries(function () use ($desk): void {
        for ($i = 0; $i < 20; $i++) {
            device_send($desk, 'GET', '/_me')->assertOk();
        }
    });
    expect($queries)->toBe([]);

    Carbon::setTestNow($signedAt->copy()->addSeconds(5 * 60 - 1));
    expect(device_queries(fn () => device_send($desk, 'GET', '/_me')))->toBe([]);

    Carbon::setTestNow($signedAt->copy()->addSeconds(5 * 60));
    $touches = device_queries(fn () => device_send($desk, 'GET', '/_me'));
    expect($touches)->toHaveCount(1)
        ->and(strtolower($touches[0]))->toStartWith('update')
        ->and(Carbon::parse(device_row($desk->session())->last_seen_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(device_queries(fn () => device_send($desk, 'GET', '/_me')))->toBe([]);
});

it('runs the same queries as without the middleware on a signed-in page, and none for a guest', function () {
    $desk = new DeviceBrowser;
    device_sign_in($desk, host_user('zara'));
    $all = function (Closure $callback): array {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $callback();

        return $queries;
    };

    $with = $all(fn () => device_send($desk, 'GET', '/_me'));
    $router = app('router');
    $group = $router->getMiddlewareGroups()['web'];
    $router->middlewareGroup('web', array_values(array_filter($group, fn ($middleware): bool => $middleware !== TrackSignedInDevice::class)));
    $without = $all(fn () => device_send($desk, 'GET', '/_me'));
    $router->middlewareGroup('web', $group);
    $guest = $all(fn () => device_send(new DeviceBrowser, 'GET', '/_probe'));

    expect($group)->toContain(TrackSignedInDevice::class)
        ->and($with)->toBe($without)
        ->and(preg_grep('/signed_in_devices|"users"/', $guest))->toBe([]);
});

it('never moves last_seen_at back', function () {
    $desk = new DeviceBrowser;
    device_sign_in($desk, host_user('zara'));
    $row = device_row($desk->session());
    $later = Carbon::parse($row->last_seen_at)->addMinutes(30);
    DB::table('signed_in_devices')->where('id', $row->id)->update(['last_seen_at' => $later]);

    $this->travel(5)->minutes();
    device_send($desk, 'GET', '/_me')->assertOk();

    expect(Carbon::parse(device_row($desk->session())->last_seen_at)->equalTo($later))->toBeTrue()
        ->and(device_signed_in($desk))->toBeTrue();
});

// ── Regenerate ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

it('moves the row with a regenerate, and signs out a request still carrying the old id', function () {
    $rex = host_user('rex');
    $laptop = new DeviceBrowser;
    $old = device_sign_in($laptop, $rex);
    $deviceId = device_row($old)->id;
    $stale = new DeviceBrowser;
    $stale->cookies = $laptop->cookies;

    device_send($laptop, 'POST', '/_regenerate')->assertOk();
    $new = $laptop->session();

    expect($new)->not->toBe($old)
        ->and(device_rows($rex))->toHaveCount(1)
        ->and(device_row($new)?->id)->toBe($deviceId)
        ->and(device_row($old))->toBeNull()
        // Its payload is still in the store, but it is signed out instead of moving the row back.
        ->and(file_exists(device_file($old)))->toBeTrue()
        ->and(device_signed_in($stale))->toBeFalse()
        ->and(device_row($new)?->id)->toBe($deviceId)
        ->and(device_signed_in($laptop))->toBeTrue();
});

it('still refuses a retired id when the cache store is down: the row decides', function () {
    Exceptions::fake();
    $laptop = new DeviceBrowser;
    device_sign_in($laptop, host_user('rex'));
    $stale = new DeviceBrowser;
    $stale->cookies = $laptop->cookies;
    device_send($laptop, 'POST', '/_regenerate')->assertOk();
    $new = $laptop->session();

    config()->set('concierge.devices.store', 'down');

    expect(device_signed_in($stale))->toBeFalse()
        ->and(device_signed_in($laptop))->toBeTrue()
        ->and($this->down->calls)->toBe(2);
    Exceptions::assertReportedCount(2);
    Exceptions::assertNotReported(fn (RuntimeException $e) => str_contains($e->getMessage(), $new) || ! str_contains($e->getMessage(), 'could not read the cache store (RuntimeException)'));
});

// ── Signing another device out ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

it('signs another device out on each session driver', function (string $driver) {
    config()->set('session.driver', $driver);
    config()->set('session.store', 'files');
    $owner = host_user('owner');
    $a = new DeviceBrowser;
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.7');
    device_sign_in($a, $owner);
    $bId = device_sign_in($b, $owner);
    $stored = fn (): bool => match ($driver) {
        'database' => DB::table('sessions')->where('id', $bId)->exists(),
        'file' => is_file(device_file($bId)),
        'memcached' => Cache::store('files')->get($bId) !== null,
    };

    expect($stored())->toBeTrue()->and(device_signed_in($b))->toBeTrue();

    expect(device_sign_out($a, (int) device_row($bId)->id))->toBe('signed_out')
        ->and($stored())->toBeFalse()
        ->and(device_row($bId))->toBeNull()
        ->and(device_signed_in($b))->toBeFalse()
        ->and(device_signed_in($a))->toBeTrue();
})->with(['file', 'database', 'memcached']);

it('leaves the device signed in when the caller\'s transaction around its sign-out rolls back', function () {
    config()->set('session.driver', 'file');
    $owner = host_user('owner');
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.7');
    device_sign_in(new DeviceBrowser, $owner);
    $bId = device_sign_in($b, $owner);

    expect(fn () => DB::transaction(function () use ($owner, $bId) {
        SignedInDevices::signOut($owner, (int) device_row($bId)->id, null);
        throw new RuntimeException('the caller failed');
    }))->toThrow(RuntimeException::class, 'the caller failed');

    expect(device_row($bId))->not->toBeNull()
        ->and(is_file(device_file($bId)))->toBeTrue()
        ->and(device_signed_in($b))->toBeTrue();
});

it('ends a remembered device\'s session once the caller\'s transaction around its sign-out commits', function () {
    config()->set('session.driver', 'file');
    $owner = host_user('owner');
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.7');
    device_sign_in(new DeviceBrowser, $owner);
    $bId = device_sign_in($b, $owner, remember: true);
    $token = $owner->fresh()->getRememberToken();

    $result = DB::transaction(function () use ($owner, $bId) {
        $result = SignedInDevices::signOut($owner->fresh(), (int) device_row($bId)->id, null);
        expect(is_file(device_file($bId)))->toBeTrue();

        return $result;
    });

    expect($result)->toBe(DeviceSignOut::SignedOut)
        ->and(is_file(device_file($bId)))->toBeFalse()
        ->and($owner->fresh()->getRememberToken())->not->toBe($token)
        ->and(device_signed_in($b))->toBeFalse();
});

it('ends the session at once when the caller\'s only transaction is on another connection', function () {
    config()->set('session.driver', 'file');
    config()->set('database.connections.other', config('database.connections.'.config('database.default')));
    $owner = host_user('owner');
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.7');
    device_sign_in(new DeviceBrowser, $owner);
    $bId = device_sign_in($b, $owner);

    DB::connection('other')->beginTransaction();
    SignedInDevices::signOut($owner, (int) device_row($bId)->id, null);
    DB::connection('other')->rollBack();

    expect(is_file(device_file($bId)))->toBeFalse()
        ->and(device_signed_in($b))->toBeFalse();
});

it('tells the person when one of their devices is signed out, with security mail on', function () {
    config()->set('concierge.notifications.security', true);
    $owner = host_user('owner');
    $a = new DeviceBrowser;
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.7');
    device_sign_in($a, $owner);
    $bId = device_sign_in($b, $owner);
    Notification::fake();

    expect(device_sign_out($a, (int) device_row($bId)->id))->toBe('signed_out');

    Notification::assertSentTo($owner, SecurityNoticeNotification::class, fn (SecurityNoticeNotification $n) => $n->kind === 'device_signed_out');
});

it('signs a cookie session out by its mark, and at its next touch when the mark could not be written', function () {
    Exceptions::fake();
    config()->set('session.driver', 'cookie');
    $owner = host_user('cookie-owner');
    $a = new DeviceBrowser;
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.7');
    device_sign_in($a, $owner);
    $bId = device_sign_in($b, $owner);

    expect(device_signed_in($b))->toBeTrue()
        ->and(device_sign_out($a, (int) device_row($bId)->id))->toBe('signed_out')
        ->and(device_signed_in($a))->toBeTrue()
        ->and(device_signed_in($b))->toBeFalse()
        ->and(device_row($bId))->toBeNull();

    // The cache store down during the sign-out: the row is retired, and the device is out at its first touch after N minutes.
    $c = new DeviceBrowser(DEVICE_WINDOWS, '198.51.100.9');
    $cId = device_sign_in($c, $owner);
    $cAt = Carbon::now();
    config()->set('concierge.devices.store', 'down');
    expect(device_sign_out($a, (int) device_row($cId)->id))->toBe('signed_out_at_next_touch');
    config()->set('concierge.devices.store', null);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'could not be marked revoked in the cache store (RuntimeException)'));

    Carbon::setTestNow($cAt->copy()->addSeconds(5 * 60 - 1));
    expect(device_signed_in($c))->toBeTrue();
    Carbon::setTestNow($cAt->copy()->addSeconds(5 * 60));
    expect(device_signed_in($c))->toBeFalse()
        ->and(device_row($cId))->toBeNull();
});

it('reaches only the person\'s own devices, and never the current one', function () {
    $xena = host_user('xena');
    $yuri = host_user('yuri');
    $x = new DeviceBrowser;
    $y = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.30');
    $xId = device_sign_in($x, $xena);
    $yId = device_sign_in($y, $yuri);

    expect(device_sign_out($x, (int) device_row($yId)->id))->toBe('missing')
        ->and(device_row($yId))->not->toBeNull()
        ->and(device_signed_in($y))->toBeTrue()
        ->and(device_sign_out($x, 999999))->toBe('missing')
        ->and(device_sign_out($x, (int) device_row($xId)->id))->toBe('current')
        ->and(device_row($xId))->not->toBeNull()
        ->and(device_signed_in($x))->toBeTrue()
        ->and(collect(device_send($x, 'GET', '/_devices')->json())->pluck('id')->all())->toBe([(int) device_row($xId)->id])
        ->and(Schema::getColumnListing('signed_in_devices'))->not->toContain('workspace_id');
});

it('signs out a session another account signed in on, rather than giving it the row', function () {
    $xena = host_user('xena');
    $yuri = host_user('yuri');
    $shared = new DeviceBrowser;
    $sharedId = device_sign_in($shared, $xena);
    device_write_back($sharedId, (string) file_get_contents(device_file($sharedId)), function (array $data) use ($yuri): array {
        $data[Auth::guard('web')->getName()] = $yuri->id;

        return $data;
    });

    expect(device_signed_in($shared))->toBeFalse()
        ->and(device_row($sharedId)?->user_id)->toEqual($xena->id)
        ->and(device_rows($yuri))->toHaveCount(0);
});

it('signs out a device whose session is already gone from the store, once', function (string $driver) {
    Exceptions::fake();
    config()->set('session.driver', $driver);
    config()->set('session.store', 'files');
    $gone = host_user('gone');
    $a = new DeviceBrowser;
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.40');
    device_sign_in($a, $gone);
    $bId = device_sign_in($b, $gone);
    $driver === 'file' ? unlink(device_file($bId)) : Cache::store('files')->forget($bId);
    $device = (int) device_row($bId)->id;

    expect(device_sign_out($a, $device))->toBe('signed_out')
        ->and(device_row($bId))->toBeNull()
        ->and(device_sign_out($a, $device))->toBe('missing');
    Exceptions::assertNothingReported();
})->with(['file', 'memcached']);

// ── A session written back after it was signed out ─────────────────────────────────────────────────────────────────────────────────────────────

it('signs out a session written back after another device signed it out, and gives it no new row', function () {
    $race = host_user('race');
    $a = new DeviceBrowser;
    device_sign_in($a, $race);
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.50');
    $bId = device_sign_in($b, $race);
    $inFlight = (string) file_get_contents(device_file($bId));
    device_sign_out($a, (int) device_row($bId)->id);
    // B's request that was in flight finishes, and writes its session back.
    device_write_back($bId, $inFlight);
    $count = device_live_rows();

    expect(device_signed_in($b))->toBeFalse()
        ->and(device_live_rows())->toBe($count)
        ->and(device_row($bId))->toBeNull();

    // The same with its marker gone (the cache flushed): still signed in before N minutes, out at the touch, and never a new row.
    $c = new DeviceBrowser(DEVICE_WINDOWS, '198.51.100.51');
    $cId = device_sign_in($c, $race);
    $cAt = Carbon::now();
    $inFlight = (string) file_get_contents(device_file($cId));
    device_sign_out($a, (int) device_row($cId)->id);
    device_write_back($cId, $inFlight);
    Cache::store('array')->forget(device_marker($cId));
    $count = device_live_rows();

    Carbon::setTestNow($cAt->copy()->addSeconds(5 * 60 - 1));
    expect(device_signed_in($c))->toBeTrue()->and(device_row($cId))->toBeNull();
    Carbon::setTestNow($cAt->copy()->addSeconds(5 * 60));
    expect(device_signed_in($c))->toBeFalse()
        ->and(device_row($cId))->toBeNull()
        ->and(device_live_rows())->toBe($count);

    // With no concierge.device and no marker either, the retired row's HMAC refuses it a new row at once.
    $d = new DeviceBrowser(DEVICE_WINDOWS, '198.51.100.52');
    $dId = device_sign_in($d, $race);
    $inFlight = (string) file_get_contents(device_file($dId));
    device_sign_out($a, (int) device_row($dId)->id);
    Cache::store('array')->forget(device_marker($dId));
    device_write_back($dId, $inFlight, function (array $data): array {
        unset($data['concierge']['device']);

        return $data;
    });
    $retired = DB::table('signed_in_devices')->where('session_hash', SignedInDevices::hash($dId))->first();

    expect(device_signed_in($d))->toBeFalse()
        ->and(device_row($dId))->toBeNull()
        ->and([$retired->user_id, $retired->session_id, $retired->browser, $retired->platform, $retired->ip_prefix, $retired->country])->toBe([null, null, null, null, null, null])
        ->and(Carbon::parse($retired->last_seen_at)->greaterThan(SignedInDevices::staleBefore()))->toBeTrue();
});

it('retires this device\'s row on sign-out, so a request in flight that writes it back is signed out too', function () {
    $race = host_user('race');
    $d = new DeviceBrowser(DEVICE_WINDOWS, '198.51.100.52');
    $dId = device_sign_in($d, $race);
    $dAt = Carbon::now();
    $inFlight = (string) file_get_contents(device_file($dId));
    $writeBack = function (?Closure $change = null) use ($d, $dId, $inFlight): void {
        device_write_back($dId, $inFlight, $change);
        $d->cookies = ['s' => $dId];
    };

    device_send($d, 'POST', '/_logout')->assertOk();
    $retired = DB::table('signed_in_devices')->where('session_hash', SignedInDevices::hash($dId))->first();
    expect($retired->user_id)->toBeNull()
        ->and($retired->session_id)->toBeNull()
        ->and(Cache::store('array')->get(device_marker($dId)))->toBeTrue();

    $writeBack();
    $count = device_live_rows();
    expect(device_signed_in($d))->toBeFalse()->and(device_live_rows())->toBe($count);

    // With its marker gone too: still signed in before N minutes, out at the touch.
    Cache::store('array')->forget(device_marker($dId));
    $writeBack();
    Carbon::setTestNow($dAt->copy()->addSeconds(5 * 60 - 1));
    expect(device_signed_in($d))->toBeTrue()->and(device_row($dId))->toBeNull();
    Carbon::setTestNow($dAt->copy()->addSeconds(5 * 60));
    expect(device_signed_in($d))->toBeFalse()->and(device_live_rows())->toBe($count);

    // Written back with no concierge.device and no marker: signed out at once, its retired HMAC refusing it a new row.
    $writeBack(function (array $data): array {
        unset($data['concierge']['device']);

        return $data;
    });
    expect(device_signed_in($d))->toBeFalse()->and(device_live_rows())->toBe($count);
});

it('retires the row a session had when another account signs in over it, in the transaction that writes the new row', function () {
    $race = host_user('race');
    $prior = host_user('prior');
    $e = new DeviceBrowser(DEVICE_WINDOWS, '198.51.100.53');
    $eId = device_sign_in($e, $race);
    $eRow = (int) device_row($eId)->id;
    $eAt = Carbon::now();
    $inFlight = (string) file_get_contents(device_file($eId));

    $log = [];
    DB::listen(function ($query) use (&$log): void {
        if (str_contains($query->sql, 'signed_in_devices')) {
            $log[] = [strtok(strtolower(ltrim($query->sql)), ' '), $query->connection->transactionLevel()];
        }
    });
    device_sign_in($e, $prior);
    $newId = $e->session();
    $replaced = DB::table('signed_in_devices')->where('id', $eRow)->first();
    $retireAt = array_key_first(array_filter($log, fn (array $entry): bool => $entry[0] === 'update'));
    $insertAt = array_key_first(array_filter($log, fn (array $entry): bool => $entry[0] === 'insert'));

    expect($newId)->not->toBe($eId)
        ->and(device_row($newId)?->user_id)->toEqual($prior->id)
        ->and(device_row($eId))->toBeNull()
        ->and([$replaced->user_id, $replaced->session_id, $replaced->session_hash])->toBe([null, null, SignedInDevices::hash($eId)])
        ->and(Cache::store('array')->get(device_marker($eId)))->toBeTrue()
        // Both writes inside the transaction (one level above the test's own).
        ->and($retireAt)->toBeLessThan($insertAt)
        ->and($log[$retireAt][1])->toBe($log[$insertAt][1])
        ->and($log[$insertAt][1])->toBeGreaterThan(DB::transactionLevel());

    // The replaced id, written back by a request in flight, can't go on as the previous account.
    $writeBack = function (?Closure $change = null) use ($e, $eId, $inFlight): void {
        device_write_back($eId, $inFlight, $change);
        $e->cookies = ['s' => $eId];
    };
    $count = device_live_rows();
    $writeBack();
    expect(device_signed_in($e))->toBeFalse()->and(device_live_rows())->toBe($count);

    Cache::store('array')->forget(device_marker($eId));
    $writeBack();
    Carbon::setTestNow($eAt->copy()->addSeconds(5 * 60));
    expect(device_signed_in($e))->toBeFalse();

    $writeBack(function (array $data): array {
        unset($data['concierge']['device']);

        return $data;
    });
    expect(device_signed_in($e))->toBeFalse()->and(device_live_rows())->toBe($count);
});

it('leaves a regenerated session\'s old id a retired row, so it is never given one again', function () {
    $f = new DeviceBrowser(DEVICE_WINDOWS, '198.51.100.54');
    $fId = device_sign_in($f, host_user('race'));
    $payload = (string) file_get_contents(device_file($fId));
    device_send($f, 'POST', '/_regenerate')->assertOk();
    $moved = DB::table('signed_in_devices')->where('session_hash', SignedInDevices::hash($fId))->first();

    expect(device_row($f->session()))->not->toBeNull()
        ->and([$moved->user_id, $moved->session_id])->toBe([null, null]);

    Cache::store('array')->forget(device_marker($fId));
    device_write_back($fId, $payload, function (array $data): array {
        unset($data['concierge']['device']);

        return $data;
    });
    $stale = new DeviceBrowser(DEVICE_WINDOWS, '198.51.100.54');
    $stale->cookies = ['s' => $fId];
    $count = device_live_rows();

    expect(device_signed_in($stale))->toBeFalse()
        ->and(device_live_rows())->toBe($count)
        ->and(device_signed_in($f))->toBeTrue();
});

// ── Sessions from before tracking ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

/** A signed-in session the middleware hasn't seen: written straight to the store, as one from before devices were turned on. */
function device_untracked_session(User $user): string
{
    $id = Str::random(40);
    file_put_contents(device_file($id), serialize(['_token' => str_repeat('t', 40), Auth::guard('web')->getName() => $user->id]));
    // The file handler reads its modified time as the session's last activity.
    touch(device_file($id), now()->getTimestamp());

    return $id;
}

it('gives a session from before tracking its row on its next request, once, even when two first requests race', function () {
    $twin = host_user('twin');
    $sessionId = device_untracked_session($twin);
    $payload = (string) file_get_contents(device_file($sessionId));
    $first = new DeviceBrowser(DEVICE_WINDOWS, '192.0.2.9');
    $first->cookies = ['s' => $sessionId];
    $second = new DeviceBrowser;
    $second->cookies = ['s' => $sessionId];

    expect(device_signed_in($first))->toBeTrue()
        ->and(device_row($sessionId)?->browser)->toBe('Firefox')
        ->and(device_row($sessionId)?->ip_prefix)->toBe('192.0.2.0/24');

    // The second request read the session before the first saved it.
    file_put_contents(device_file($sessionId), $payload);
    expect(device_signed_in($second))->toBeTrue()
        ->and(device_rows($twin))->toHaveCount(1)
        ->and(SignedInDevices::track(Request::create('/'), $sessionId, $twin->id, false))->toBe((int) device_rows($twin)->sole()->id)
        ->and(device_rows($twin))->toHaveCount(1);
});

it('adopts a kit app\'s row for a session the kit tracked', function () {
    $kit = host_user('kit');
    $sessionId = device_untracked_session($kit);
    $payload = unserialize((string) file_get_contents(device_file($sessionId)));
    // The kit's own row and session key, under the same table and HMAC.
    $kitRow = DB::table('signed_in_devices')->insertGetId(['user_id' => $kit->id, 'session_hash' => SignedInDevices::hash($sessionId), 'session_id' => Crypt::encryptString($sessionId), 'browser' => 'Edge', 'platform' => 'Windows', 'remembered' => false, 'created_at' => now(), 'last_seen_at' => now()]);
    file_put_contents(device_file($sessionId), serialize($payload + ['kit' => ['device' => ['id' => $kitRow, 'user' => $kit->id, 'sid' => $sessionId, 'at' => now()->getTimestamp()]]]));
    $browser = new DeviceBrowser;
    $browser->cookies = ['s' => $sessionId];

    expect(device_signed_in($browser))->toBeTrue()
        ->and(device_rows($kit)->pluck('id')->all())->toBe([$kitRow])
        ->and(device_rows($kit)->sole()->browser)->toBe('Edge');
});

// ── Remember-me ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

it('cycles the remember-me token when it signs out a remembered device, so its recaller no longer signs in', function () {
    // The recaller carries a hash of the password, so the person has one.
    $rem = host_user('rem');
    $rem->forceFill(['password' => bcrypt('a long synthetic passphrase')])->save();
    $a = new DeviceBrowser;
    device_sign_in($a, $rem);
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.60');
    $bId = device_sign_in($b, $rem, remember: true);
    $recaller = collect($b->cookies)->filter(fn ($value, string $name): bool => str_starts_with($name, 'remember_web_'));
    $tokenBefore = $rem->fresh()->remember_token;

    // Control: the recaller cookie alone signs in, as a new session whose row is remembered.
    $fromRecaller = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.60');
    $fromRecaller->cookies = $recaller->all();
    expect($recaller)->toHaveCount(1)
        ->and(device_signed_in($fromRecaller))->toBeTrue()
        ->and((bool) device_row($fromRecaller->session())->remembered)->toBeTrue();

    expect(device_sign_out($a, (int) device_row($bId)->id))->toBe('signed_out')
        ->and($rem->fresh()->remember_token)->not->toBe($tokenBefore);

    $again = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.60');
    $again->cookies = $recaller->all();
    expect(device_signed_in($again))->toBeFalse();
});

// ── Signing out every other device ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

it('signs out every other device on each session driver, and keeps this one', function (string $driver) {
    config()->set('session.driver', $driver);
    config()->set('session.store', 'files');
    $user = host_user('everywhere');
    $a = new DeviceBrowser;
    $aId = device_sign_in($a, $user);
    $others = [new DeviceBrowser(DEVICE_IPHONE, '198.51.100.70'), new DeviceBrowser(DEVICE_WINDOWS, '198.51.100.71')];
    foreach ($others as $other) {
        device_sign_in($other, $user);
    }
    $tokenBefore = $user->fresh()->remember_token;

    expect(device_send($a, 'POST', '/_devices/others')->assertOk()->json('ended'))->toBe(2)
        ->and(array_filter($others, 'device_signed_in'))->toBe([])
        ->and(device_rows($user)->pluck('session_hash')->all())->toBe([SignedInDevices::hash($aId)])
        ->and(device_signed_in($a))->toBeTrue()
        ->and($user->fresh()->remember_token)->not->toBe($tokenBefore);
})->with(['file', 'database', 'memcached', 'cookie']);

it('sweeps the person\'s untracked database sessions too', function () {
    config()->set('session.driver', 'database');
    $user = host_user('swept');
    $a = new DeviceBrowser;
    device_sign_in($a, $user);
    DB::table('sessions')->insert(['id' => $untracked = Str::random(40), 'user_id' => $user->id, 'payload' => base64_encode(serialize([])), 'last_activity' => now()->getTimestamp()]);

    expect(device_send($a, 'POST', '/_devices/others')->json('ended'))->toBe(1)
        ->and(DB::table('sessions')->where('id', $untracked)->exists())->toBeFalse()
        ->and(device_signed_in($a))->toBeTrue();
});

it('gives no row to a session from before tracking once every other device was signed out, while it could still be alive', function () {
    $user = host_user('closed');
    $a = new DeviceBrowser;
    device_sign_in($a, $user);
    $untracked = device_untracked_session($user);

    device_send($a, 'POST', '/_devices/others')->assertOk();
    $old = new DeviceBrowser;
    $old->cookies = ['s' => $untracked];

    expect(device_signed_in($old))->toBeFalse()
        ->and(device_row($untracked))->toBeNull()
        ->and(device_rows($user))->toHaveCount(1)
        ->and(device_signed_in($a))->toBeTrue();

    // A new sign-in still gets its row.
    $fresh = new DeviceBrowser(DEVICE_WINDOWS);
    expect(device_row(device_sign_in($fresh, $user)))->not->toBeNull();

    // Once the session lifetime has passed, any session that was idle then has expired, so the close lapses with the other stale rows.
    $this->travel(120 + 5 + 1)->minutes();
    $later = new DeviceBrowser;
    $later->cookies = ['s' => device_untracked_session($user)];
    expect(device_signed_in($later))->toBeTrue()
        ->and(device_row($later->session()))->not->toBeNull();
});

it('signs out every device, and changes nothing when the table is missing', function () {
    $user = host_user('all');
    $a = new DeviceBrowser;
    device_sign_in($a, $user);
    $b = new DeviceBrowser(DEVICE_IPHONE);
    device_sign_in($b, $user);

    expect(SignedInDevices::endAll($user))->toBe(2)
        ->and(device_signed_in($a))->toBeFalse()
        ->and(device_signed_in($b))->toBeFalse()
        ->and(device_rows($user))->toHaveCount(0);

    $c = new DeviceBrowser;
    device_sign_in($c, $user);
    $d = new DeviceBrowser(DEVICE_IPHONE);
    $dId = device_sign_in($d, $user);
    $tokenBefore = $user->fresh()->remember_token;
    Schema::drop('signed_in_devices');

    expect(fn () => app(Concierge::class)->signOutOtherDevices($user->fresh()))->toThrow(QueryException::class)
        ->and($user->fresh()->remember_token)->toBe($tokenBefore)
        ->and(is_file(device_file($dId)))->toBeTrue();
});

it('deletes a person\'s devices with their user row', function () {
    $user = host_user('hard');
    device_sign_in(new DeviceBrowser, $user);
    expect(device_rows($user))->toHaveCount(1);

    DB::table('users')->where('id', $user->id)->delete();

    expect(device_rows($user))->toHaveCount(0);
});

// ── Listing and retention ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

it('lists the person\'s live devices, most recent first, marking this one and leaving out the session id', function () {
    $user = host_user('lister');
    $a = new DeviceBrowser;
    $aId = device_sign_in($a, $user);
    $this->travel(1)->minutes();
    $bId = device_sign_in(new DeviceBrowser(DEVICE_IPHONE, '2001:db8:1234::9'), $user, remember: true);
    device_sign_in(new DeviceBrowser, host_user('someone-else'));

    $listed = device_send($a, 'GET', '/_devices')->assertOk();

    expect($listed->json())->toBe([
        ['id' => (int) device_row($bId)->id, 'description' => 'Safari on iOS', 'ip' => '2001:db8:1234::/48', 'current' => false, 'remembered' => true],
        ['id' => (int) device_row($aId)->id, 'description' => 'Chrome on macOS', 'ip' => '203.0.113.0/24', 'current' => true, 'remembered' => false],
    ])
        ->and($listed->getContent())->not->toContain(SignedInDevices::hash($aId))->not->toContain($aId)
        ->and(app(Concierge::class)->devicesOf($user))->toHaveCount(2);
});

it('hides a row last seen past the session lifetime plus N, and prunes it', function () {
    $user = host_user('retained');
    $liveId = device_sign_in(new DeviceBrowser, $user);
    $staleId = device_sign_in(new DeviceBrowser(DEVICE_IPHONE), $user);
    $justId = device_sign_in(new DeviceBrowser(DEVICE_WINDOWS), $user);
    DB::table('signed_in_devices')->where('id', device_row($staleId)->id)->update(['last_seen_at' => now()->subMinutes(120 + 5)]);
    DB::table('signed_in_devices')->where('id', device_row($justId)->id)->update(['last_seen_at' => now()->subMinutes(120 + 5)->addSecond()]);
    $stale = (int) device_row($staleId)->id;

    expect(collect(SignedInDevices::list($user->id))->pluck('id')->all())->toEqualCanonicalizing([(int) device_row($liveId)->id, (int) device_row($justId)->id]);

    Artisan::call('model:prune', ['--model' => [SignedInDevice::class]]);

    expect(DB::table('signed_in_devices')->where('id', $stale)->exists())->toBeFalse()
        ->and(device_row($liveId))->not->toBeNull()
        ->and(device_row($justId))->not->toBeNull()
        ->and((new SignedInDevice)->toArray())->toBe([])
        ->and((new SignedInDevice)->getHidden())->toBe(['session_hash', 'session_id']);
});

// ── APP_KEY rotation ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

function device_rotate_key(array $previous): void
{
    config()->set('app.previous_keys', $previous);
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

it('keeps devices signed in across an APP_KEY rotation, keeps signed-out ones out, and rewrites each row at its touch', function () {
    $user = host_user('rotation');
    $a = new DeviceBrowser;
    device_sign_in($a, $user);
    $b = new DeviceBrowser(DEVICE_IPHONE);
    $bId = device_sign_in($b, $user);
    $d = new DeviceBrowser(DEVICE_WINDOWS);
    $dId = device_sign_in($d, $user);
    device_sign_out($a, (int) device_row($dId)->id);
    $old = config('app.key');
    $holdsCurrentKey = fn (object $row, string $id): bool => (function () use ($row, $id): bool {
        try {
            return (new Encrypter(base64_decode(substr((string) config('app.key'), 7)), 'AES-256-CBC'))->decryptString($row->session_id) === $id;
        } catch (Throwable) {
            return false;
        }
    })();

    device_rotate_key([$old]);

    expect(device_signed_in($a))->toBeTrue()
        ->and(device_signed_in($b))->toBeTrue()
        // Signed out before the rotation, it stays out: its marker is read under the previous key's HMAC too.
        ->and(device_signed_in($d))->toBeFalse()
        ->and($holdsCurrentKey(device_row($bId), $bId))->toBeFalse();

    $this->travel(5)->minutes();
    expect(device_signed_in($b))->toBeTrue()
        ->and(device_row($bId)->session_hash)->toBe(SignedInDevices::hash($bId))
        ->and($holdsCurrentKey(device_row($bId), $bId))->toBeTrue();

    // With the previous key retired, A signs B out: its session id decrypts and is destroyed.
    device_send($a, 'GET', '/_me')->assertOk();
    config()->set('app.previous_keys', []);
    expect(device_sign_out($a, (int) device_row($bId)->id))->toBe('signed_out')
        ->and(is_file(device_file($bId)))->toBeFalse()
        ->and(device_signed_in($b))->toBeFalse();
});

it('signs out a device whose stored session id won\'t decrypt, and reports it without the id', function () {
    Exceptions::fake();
    $user = host_user('broken');
    $a = new DeviceBrowser;
    device_sign_in($a, $user);
    $c = new DeviceBrowser(DEVICE_IPHONE);
    $cId = device_sign_in($c, $user);
    DB::table('signed_in_devices')->where('id', device_row($cId)->id)->update(['session_id' => 'not-a-ciphertext']);

    expect(device_sign_out($a, (int) device_row($cId)->id))->toBe('signed_out')
        ->and(device_row($cId))->toBeNull()
        ->and(device_signed_in($c))->toBeFalse();
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'DecryptException') && ! str_contains($e->getMessage(), $cId) && ! str_contains($e->getMessage(), 'not-a-ciphertext'));
});

it('keeps no static state, so a long-lived worker serves two people in turn', function () {
    expect((new ReflectionClass(TrackSignedInDevice::class))->getStaticProperties())->toBe([])
        ->and((new ReflectionClass(SignedInDevices::class))->getStaticProperties())->toBe([]);

    $one = new DeviceBrowser;
    $oneId = device_sign_in($one, $o1 = host_user('one'));
    $two = new DeviceBrowser(DEVICE_IPHONE);
    $twoId = device_sign_in($two, $o2 = host_user('two'));
    $this->travel(5)->minutes();
    foreach ([$one, $two, $one, $two] as $browser) {
        device_send($browser, 'GET', '/_me')->assertOk();
    }

    expect(device_row($oneId)->user_id)->toEqual($o1->id)
        ->and(device_row($twoId)->user_id)->toEqual($o2->id)
        ->and(Carbon::parse(device_row($oneId)->last_seen_at)->equalTo(now()))->toBeTrue()
        ->and(Carbon::parse(device_row($twoId)->last_seen_at)->equalTo(now()))->toBeTrue();
});

// ── The migration ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

it('leaves a kit app\'s signed_in_devices table and its rows alone, and refuses to take over any other', function () {
    $migration = require __DIR__.'/../../database/migrations/create_signed_in_devices_table.php';
    Schema::drop('signed_in_devices');
    // The kit's table, as its migrations create it.
    Schema::create('signed_in_devices', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->char('session_hash', 64)->unique();
        $table->text('session_id')->nullable();
        $table->string('browser', 40)->nullable();
        $table->string('platform', 40)->nullable();
        $table->string('ip_prefix', 45)->nullable();
        $table->char('country', 2)->nullable();
        $table->boolean('remembered')->default(false);
        $table->timestamp('created_at');
        $table->timestamp('last_seen_at');
        $table->index(['user_id', 'last_seen_at']);
        $table->index('last_seen_at');
    });
    DB::table('signed_in_devices')->insert(['user_id' => host_user('kit')->id, 'session_hash' => str_repeat('a', 64), 'created_at' => now(), 'last_seen_at' => now()]);

    $migration->up();
    expect(DB::table('signed_in_devices')->count())->toBe(1);

    Schema::drop('signed_in_devices');
    Schema::create('signed_in_devices', function (Blueprint $table) {
        $table->id();
        $table->string('serial');
    });

    expect(fn () => $migration->up())->toThrow(UnsupportedConfiguration::class, 'php artisan migrate')
        ->and(Schema::getColumnListing('signed_in_devices'))->toBe(['id', 'serial']);
});

it('names the browser a person actually uses, not the engine it is built on', function (string $agent, array $expected) {
    expect(SignedInDevices::agentParts($agent))->toBe($expected);
})->with([
    'Firefox on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/133.0 Mobile/15E148 Safari/605.1.15', ['Firefox', 'iOS']],
    'Edge on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 EdgiOS/131.0.2903.68 Mobile/15E148 Safari/605.1.15', ['Edge', 'iOS']],
    'Chrome on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.6778.73 Mobile/15E148 Safari/604.1', ['Chrome', 'iOS']],
    'Safari on iPhone' => [DEVICE_IPHONE, ['Safari', 'iOS']],
    'Edge on Android' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 EdgA/131.0.2903.70', ['Edge', 'Android']],
    'Samsung Internet' => ['Mozilla/5.0 (Linux; Android 14; SAMSUNG SM-S921B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36', ['Samsung Internet', 'Android']],
    'Vivaldi on Android' => ['Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 Vivaldi/7.0.3495.6', ['Vivaldi', 'Android']],
    'Opera on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) OPiOS/16.0.15 Mobile/15E148 Safari/9537.53', ['Opera', 'iOS']],
    'Chrome on a Mac' => [DEVICE_MAC, ['Chrome', 'macOS']],
    'Firefox on Windows' => [DEVICE_WINDOWS, ['Firefox', 'Windows']],
]);
