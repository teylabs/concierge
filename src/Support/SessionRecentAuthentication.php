<?php

namespace Tey\Concierge\Support;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Session\Session;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Contracts\RecentAuthentication;

/**
 * Reads Laravel's password confirmation timestamp (set by Fortify's
 * password.confirm), or a two-factor confirmation recorded with
 * Concierge::confirmedTwoFactor(), and only for the currently authenticated user.
 */
class SessionRecentAuthentication implements RecentAuthentication
{
    public const string TWO_FACTOR_KEY = 'concierge.two_factor_confirmed_at';

    public function __construct(protected AuthFactory $auth) {}

    public function confirmed(Member $user): bool
    {
        if (! app()->bound('session.store') || (int) $this->auth->guard()->id() !== (int) $user->getKey()) {
            return false;
        }

        $session = app(Session::class);
        $twoFactor = $session->get(self::TWO_FACTOR_KEY);
        $twoFactorAt = is_array($twoFactor) && ($twoFactor['user'] ?? null) === (string) $user->getKey() ? (int) ($twoFactor['at'] ?? 0) : 0;
        $confirmedAt = max((int) $session->get('auth.password_confirmed_at', 0), $twoFactorAt);
        $timeout = (int) (config('concierge.recent_authentication_seconds') ?? config('auth.password_timeout', 10800));

        return $confirmedAt > 0 && now()->getTimestamp() - $confirmedAt < $timeout;
    }
}
