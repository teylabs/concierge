<?php

namespace Tey\Concierge\Devices;

/** What Concierge::signOutDevice() did. */
enum DeviceSignOut: string
{
    /** No device of the person's by that id: someone else's, or one already signed out. */
    case Missing = 'missing';

    /** The request's own device: sign out here instead. Nothing changed. */
    case Current = 'current';

    /** Signed out: its next request is a guest's. Inside the caller's transaction, once that commits. */
    case SignedOut = 'signed_out';

    /** Its row is gone but the cache and session stores couldn't be reached: it is signed out within concierge.devices.touch_minutes. */
    case SignedOutAtNextTouch = 'signed_out_at_next_touch';
}
