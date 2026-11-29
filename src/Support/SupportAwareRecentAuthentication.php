<?php

namespace Tey\Concierge\Support;

use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Contracts\RecentAuthentication;

/**
 * Wraps whichever RecentAuthentication the host binds: a support session never counts as recently authenticated, so
 * everything that asks for it (transferring ownership, forcing a password reset) is refused while support is signed in.
 */
final class SupportAwareRecentAuthentication implements RecentAuthentication
{
    public function __construct(private readonly RecentAuthentication $inner) {}

    public function confirmed(Member $user): bool
    {
        return SupportSessions::current() === null && $this->inner->confirmed($user);
    }
}
