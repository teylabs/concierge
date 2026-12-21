<?php

namespace Tey\Concierge\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tey\Concierge\Concierge;
use Tey\Concierge\Contracts\Member;

/**
 * `concierge.two-factor`: with concierge.two_factor.required on, a signed-in user without confirmed two-factor is sent to
 * concierge.two_factor.setup_route, from every route the middleware covers. Off (the default), and for a guest, it does nothing. What setup
 * needs still passes, so it can't loop: the setup route's path and anything below it, and the route names in concierge.two_factor.allow
 * (signing out, password confirmation, Fortify's two-factor routes). A JSON request gets a 403. Fails closed: a setting that isn't true or
 * false, or no setup route, stops the request. A page it turns away is kept as the session's intended URL, so setup can return there
 * (redirect()->intended()), as to an invitation the user was about to accept. The redirect flashes `RequireTwoFactor::REASON` (true), so the setup
 * page can explain that two-factor is required before continuing.
 */
class RequireTwoFactor
{
    /** Flashed on the redirect, so the setup page can say why the person was sent there. */
    public const string REASON = 'concierge.two_factor_required';

    public function __construct(protected Concierge $concierge) {}

    public function handle(Request $request, Closure $next): Response
    {
        $required = config('concierge.two_factor.required', false);

        if (! is_bool($required)) {
            throw new InvalidArgumentException('concierge.two_factor.required must be true or false, '.get_debug_type($required).' given.');
        }

        $user = $request->user();

        if (! $required || ! $user instanceof Member || $this->concierge->hasTwoFactor($user)) {
            return $next($request);
        }

        $route = config('concierge.two_factor.setup_route');

        if (! is_string($route) || ! Route::has($route)) {
            throw new RuntimeException('concierge.two_factor.required needs concierge.two_factor.setup_route to name the route where the user turns two-factor on.');
        }

        $setup = '/'.trim((string) parse_url(route($route), PHP_URL_PATH), '/');
        $path = '/'.trim($request->path(), '/');

        if ($path === $setup || ($setup !== '/' && str_starts_with($path, $setup.'/')) || $request->routeIs(...(array) config('concierge.two_factor.allow', []))) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Turn on two-factor authentication to continue.'], 403);
        }

        return ($request->isMethod('GET') ? redirect()->guest($setup) : redirect()->to($setup, 303))->with(self::REASON, true);
    }
}
