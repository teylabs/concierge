<?php

namespace Tey\Concierge\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Models\SupportSession;

/**
 * Support access (features.support_access): who may start a support session, and the session the current request runs
 * in, if any. A host reads current() to show a banner ("Signed in as … for support · End"), to say who acted in its
 * audit log, and to refuse what support must not do (the concierge.unsupported middleware does that for routes).
 */
final class SupportSessions
{
    /** The browser session key holding the support session's id. */
    public const SESSION_KEY = 'concierge.support_session';

    public static function ability(): string
    {
        return (string) config('concierge.support_access.ability', 'concierge.support');
    }

    public static function allows(Member $actor): bool
    {
        return Gate::forUser($actor)->allows(self::ability());
    }

    public static function authorize(Member $actor): void
    {
        if (! self::allows($actor)) {
            throw new AuthorizationException(__('Only support may start a support session.'), 'not_support');
        }
    }

    /**
     * Refuses an action that changes who has access, or to what, while a support session runs. Support acts as the owner only for as long as the
     * owner allowed: an invitation, a role, a restored account or a changed email would outlive the grant, so none of them happen in a session.
     */
    public static function refuseAccessChanges(): void
    {
        if (self::current() !== null) {
            Response::deny(__('A support session can\'t change who has access. End the session to do that as yourself.'), 'in_support_session')->authorize();
        }
    }

    /** The support session this request runs in, ended or not; null outside one. */
    public static function current(): ?SupportSession
    {
        if (! app()->bound('session.store') || ! request()->hasSession()) {
            return null;
        }

        $id = request()->session()->get(self::SESSION_KEY);

        return $id === null ? null : SupportSession::query()->with('grant')->find($id);
    }

    public static function active(): bool
    {
        return self::current()?->isLive() === true;
    }

    /** Minutes an owner may allow, clamped to 1..support_access.max_minutes. */
    public static function minutes(?int $minutes): int
    {
        $max = max(1, (int) config('concierge.support_access.max_minutes', 240));

        return max(1, min($max, $minutes ?? (int) config('concierge.support_access.default_minutes', 60)));
    }
}
