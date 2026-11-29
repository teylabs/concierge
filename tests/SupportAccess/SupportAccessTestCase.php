<?php

namespace Tey\Concierge\Tests\SupportAccess;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Tey\Concierge\Actions\EndSupportSession;
use Tey\Concierge\Actions\InviteMember;
use Tey\Concierge\Actions\StartSupportSession;
use Tey\Concierge\Actions\TransferOwnership;
use Tey\Concierge\Models\Membership;
use Tey\Concierge\Models\SupportGrant;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Concierge\Support\GrantSet;
use Tey\Concierge\Tests\TestCase;

/**
 * A host with support access on, and the few web routes a host would add: start and end a session, a page that
 * says who is signed in, and a route support must not use.
 */
class SupportAccessTestCase extends TestCase
{
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('concierge.features', ['membership' => true, 'tenant_invitations' => true, 'support_access' => true]);
        $app['config']->set('concierge.support_access.end_url', '/support-ended');
    }

    protected function defineRoutes($router)
    {
        Route::middleware('web')->group(function () {
            Route::post('/support/{grant}', function (Request $request, SupportGrant $grant) {
                StartSupportSession::run($request->user(), $grant, $request);

                return response('started');
            });
            Route::post('/support-end', function (Request $request) {
                app(EndSupportSession::class)->handle($request);

                return response('ended');
            });
            Route::get('/whoami', fn (Request $request) => response((string) $request->user()?->email));
            Route::post('/transfer/{membership}', function (Request $request, int $membership) {
                $request->session()->put('auth.password_confirmed_at', time());
                TransferOwnership::run($request->user(), Membership::query()->findOrFail($membership));

                return response('transferred');
            });
            Route::post('/invite/{workspace}', function (Request $request, int $workspace) {
                InviteMember::run($request->user(), ConciergeModels::workspace()::query()->findOrFail($workspace), (string) $request->input('email'), new GrantSet(['admin']));

                return response('invited');
            });
            Route::put('/password', fn () => response('changed'))->middleware('concierge.unsupported');
            Route::get('/two-factor', fn () => response('two-factor'))->middleware('password.confirm');
            Route::get('/confirm-password', fn () => response('confirm'))->name('password.confirm');
            Route::post('/logout', function (Request $request) {
                Auth::guard(config('concierge.guard'))->logout();

                return response('signed out');
            });
        });
    }
}
