<?php

// Signed-in devices over HTTP: browsers as cookie jars, each request a fresh one in the same process. Shared by tests/Devices and tests/AppMode.

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tey\Concierge\Concierge;
use Tey\Concierge\Devices\SignedInDevices;
use Workbench\App\Models\User;

const DEVICE_MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.6723.92 Safari/537.36';
const DEVICE_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
const DEVICE_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:132.0) Gecko/20100101 Firefox/132.0';

/** A browser: its cookies, user agent, address and any headers its network adds. */
final class DeviceBrowser
{
    /** @var array<string, string> */
    public array $cookies = [];

    /** @param  array<string, string>  $headers */
    public function __construct(public string $agent = DEVICE_MAC, public string $ip = '203.0.113.77', public array $headers = []) {}

    public function session(): string
    {
        return (string) ($this->cookies['s'] ?? '');
    }
}

/** One request as a fresh one in a long-lived worker. The browser keeps the cookies the response sets. */
function device_send(DeviceBrowser $browser, string $method, string $path, array $data = []): TestResponse
{
    $app = app();
    $app['auth']->forgetGuards();
    $app['session']->forgetDrivers();
    $app->forgetInstance('session.store');
    $app['cookie']->flushQueuedCookies();
    $app->forgetScopedInstances();
    $server = ['REMOTE_ADDR' => $browser->ip, 'HTTP_USER_AGENT' => $browser->agent, 'HTTP_ACCEPT' => 'application/json'];
    foreach ($browser->headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }
    $response = test()->call($method, $path, $data, $browser->cookies, [], $server);
    foreach ($response->baseResponse->headers->getCookies() as $cookie) {
        if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < Carbon::now()->getTimestamp()) {
            unset($browser->cookies[$cookie->getName()]);
        } else {
            $browser->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }
    }

    return $response;
}

function device_sign_in(DeviceBrowser $browser, User $user, bool $remember = false): string
{
    device_send($browser, 'POST', '/_login', ['id' => $user->id] + ($remember ? ['remember' => 1] : []))->assertOk();

    return $browser->session();
}

function device_signed_in(DeviceBrowser $browser): bool
{
    return device_send($browser, 'GET', '/_me')->status() === 200;
}

/** The device's row while it is signed in; a signed-out one's is retired (no person), so it is null. */
function device_row(string $sessionId): ?object
{
    return DB::table('signed_in_devices')->whereIn('session_hash', SignedInDevices::hashes($sessionId))->whereNotNull('user_id')->first();
}

function device_rows(User $user): Collection
{
    return DB::table('signed_in_devices')->where('user_id', $user->id)->orderBy('id')->get();
}

function device_sign_out(DeviceBrowser $from, int $device): string
{
    return device_send($from, 'DELETE', '/_devices/'.$device)->assertOk()->json('result');
}

function device_live_rows(): int
{
    return DB::table('signed_in_devices')->whereNotNull('user_id')->count();
}

function device_file(string $sessionId): string
{
    return test()->sessions.'/'.$sessionId;
}

function device_marker(string $sessionId): string
{
    return 'concierge.devices.revoked.'.SignedInDevices::hash($sessionId);
}

/** The session as the store holds it, with `$change` applied, written back as a request in flight writes it. */
function device_write_back(string $sessionId, string $payload, ?Closure $change = null): void
{
    $data = unserialize($payload);
    if ($change !== null) {
        $data = $change($data);
    }
    file_put_contents(device_file($sessionId), serialize($data));
}

/** @return list<string> the SQL run against signed_in_devices by $callback */
function device_queries(Closure $callback): array
{
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $callback();
    $all = $queries;
    $queries = [];

    return array_values(array_filter($all, fn (string $sql): bool => str_contains($sql, 'signed_in_devices')));
}

/** The routes the browsers use: a sign-in that regenerates after Login, as Fortify's does, and the devices API behind `auth`. */
function device_routes(array $middleware = ['web']): void
{
    Route::middleware($middleware)->group(function () {
        Route::get('/_probe', fn () => response()->json(['user' => Auth::id()]));
        // A sign-in as Fortify's: Login fires, then the session is regenerated.
        Route::post('/_login', function (Request $request) {
            Auth::guard('web')->login(User::query()->findOrFail($request->integer('id')), $request->boolean('remember'));
            $request->session()->regenerate();

            return response()->json(['user' => Auth::id()]);
        });
        Route::middleware('auth')->group(function () {
            Route::get('/_me', fn () => response()->json(['user' => Auth::id()]));
            Route::post('/_regenerate', function (Request $request) {
                $request->session()->regenerate();

                return response()->json([]);
            });
            Route::post('/_logout', function (Request $request) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json([]);
            });
            Route::get('/_devices', fn () => response()->json(array_map(
                fn ($device) => ['id' => $device->id, 'description' => $device->description(), 'ip' => $device->ipPrefix, 'current' => $device->current, 'remembered' => $device->remembered],
                app(Concierge::class)->devicesOf(Auth::user()),
            )));
            Route::delete('/_devices/{id}', fn (int $id) => response()->json(['result' => app(Concierge::class)->signOutDevice(Auth::user(), $id)->value]));
            Route::post('/_devices/others', fn () => response()->json(['ended' => app(Concierge::class)->signOutOtherDevices(Auth::user())]));
        });
    });
}
