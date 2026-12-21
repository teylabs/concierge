<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\DB;
use Tey\Concierge\Devices\SignedInDevices;

require_once __DIR__.'/../Support/Devices.php';

// App-wide mode, with the middleware placed by the app on its own routes (concierge.devices) and devices otherwise off.
beforeEach(function () {
    config()->set('session.driver', 'database');
    config()->set('session.cookie', 's');
    EncryptCookies::except('s');
    $this->disableCookieEncryption();
    device_routes(['web', 'concierge.devices']);
});

it('lists a user\'s devices and signs the others out in app-wide mode', function () {
    $owner = app_owner();
    $a = new DeviceBrowser;
    $aId = device_sign_in($a, $owner);
    $b = new DeviceBrowser(DEVICE_IPHONE, '198.51.100.7');
    $bId = device_sign_in($b, $owner);

    expect(collect(device_send($a, 'GET', '/_devices')->json())->pluck('current', 'description')->all())->toBe(['Safari on iOS' => false, 'Chrome on macOS' => true])
        ->and(device_send($a, 'POST', '/_devices/others')->json('ended'))->toBe(1)
        ->and(DB::table('sessions')->where('id', $bId)->exists())->toBeFalse()
        ->and(device_signed_in($b))->toBeFalse()
        ->and(device_rows($owner)->pluck('session_hash')->all())->toBe([SignedInDevices::hash($aId)])
        ->and(device_signed_in($a))->toBeTrue();
});
