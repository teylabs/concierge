<?php

namespace Tey\Concierge\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tey\Concierge\Actions\EndSupportSession;
use Tey\Concierge\Support\SupportSessions;

/**
 * On every web request during a support session: once its access has expired or the owner revoked it, the session
 * ends and the support person is signed back in as themselves and sent to support_access.end_url.
 */
class GuardSupportSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = SupportSessions::current();
        if ($session !== null && ! $session->isLive()) {
            $reason = $session->end_reason ?? ($session->grant->revoked_at !== null ? 'revoked' : 'expired');
            app(EndSupportSession::class)->handle($request, $reason);

            if ($request->expectsJson()) {
                abort(409, __('The support session has ended.'));
            }

            return redirect()->to((string) config('concierge.support_access.end_url', '/'));
        }

        return $next($request);
    }
}
