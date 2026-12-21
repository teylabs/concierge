<?php

use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;

it('listens for security changes with membership off', function () {
    expect(Event::hasListeners(TwoFactorAuthenticationDisabled::class))->toBeTrue();
});
