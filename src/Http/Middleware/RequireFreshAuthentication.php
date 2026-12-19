<?php

namespace Tey\Concierge\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Contracts\RecentAuthentication;

/**
 * `concierge.fresh`: a sensitive route passes only when RecentAuthentication counts the user as recently confirmed (a password confirmation,
 * or a two-factor confirmation recorded with Concierge::confirmedTwoFactor()). Otherwise the user is sent to concierge.fresh_check_route and
 * back (the intended URL), and a JSON request gets a 423 as Laravel's password.confirm gives. Fails closed: a guest, or no such route, stops
 * the request.
 */
class RequireFreshAuthentication
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof Member) {
            throw new AuthenticationException;
        }

        if (app(RecentAuthentication::class)->confirmed($user)) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Password confirmation required.'], 423);
        }

        $route = (string) config('concierge.fresh_check_route', 'password.confirm');

        if (! Route::has($route)) {
            throw new RuntimeException("concierge.fresh needs the route [{$route}] (concierge.fresh_check_route) to confirm the user.");
        }

        return redirect()->guest(route($route));
    }
}
