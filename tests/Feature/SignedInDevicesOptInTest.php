<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tey\Concierge\ConciergeServiceProvider;
use Tey\Concierge\Exceptions\UnsupportedConfiguration;
use Tey\Concierge\Http\Middleware\TrackSignedInDevice;

// Devices are off by default: nothing is tracked on `web` and no sign-in listener runs, until the app turns them on or places the middleware.
it('tracks nothing until the app turns devices on or places the middleware', function () {
    $user = host_user('ada');
    Route::middleware('web')->post('/_login', function (Request $request) use ($user) {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return 'ok';
    });
    Route::middleware(['web', 'concierge.devices'])->post('/_tracked-login', function (Request $request) use ($user) {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return 'ok';
    });

    $this->post('/_login')->assertOk();

    expect(app('router')->getMiddlewareGroups()['web'])->not->toContain(TrackSignedInDevice::class)
        // No sign-in listener: the session carries no pending device.
        ->and(session()->has('concierge.device'))->toBeFalse()
        ->and(DB::table('signed_in_devices')->count())->toBe(0);

    $this->post('/_tracked-login')->assertOk();

    expect(DB::table('signed_in_devices')->where('user_id', $user->id)->count())->toBe(1);
});

it('refuses to boot with devices on and membership off, since no migration would create the table', function () {
    config()->set('concierge.features.membership', false);
    config()->set('concierge.devices.enabled', true);

    expect(fn () => app()->register(ConciergeServiceProvider::class, force: true))
        ->toThrow(UnsupportedConfiguration::class, 'concierge.features.membership');
});
