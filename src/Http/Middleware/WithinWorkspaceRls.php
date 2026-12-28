<?php

namespace Tey\Concierge\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tey\Concierge\Concierge;
use Tey\Concierge\Tenancy\Rls;

/**
 * `concierge.rls`: runs the rest of the request in one transaction carrying the current workspace's id, so PostgreSQL's row-level security
 * shows and accepts only that workspace's rows. Place it after the middleware that resolves the workspace (concierge.member). With RLS off,
 * on another driver, or with no current workspace, it passes the request on untouched; protected tables then show nothing and refuse inserts.
 */
class WithinWorkspaceRls
{
    public function __construct(protected Concierge $concierge) {}

    public function handle(Request $request, Closure $next): Response
    {
        $workspace = Rls::enabled() ? $this->concierge->context()->current() : null;

        return $workspace === null ? $next($request) : Rls::within((int) $workspace->getKey(), fn (): Response => $next($request));
    }
}
