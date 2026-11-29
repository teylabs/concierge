<?php

namespace Tey\Concierge\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tey\Concierge\Support\SupportSessions;

/**
 * `concierge.unsupported`: a route support must not use, such as changing the password, email, two-factor or API
 * tokens, answers 403 during a support session.
 */
class RefuseDuringSupportSession
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(SupportSessions::current() !== null, 403, __('Not available during a support session.'));

        return $next($request);
    }
}
