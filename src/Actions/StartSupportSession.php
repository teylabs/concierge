<?php

namespace Tey\Concierge\Actions;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tey\Concierge\Concerns\Runnable;
use Tey\Concierge\Concierge;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Events\SupportSessionStarted;
use Tey\Concierge\Exceptions\UnsupportedConfiguration;
use Tey\Concierge\Models\SupportGrant;
use Tey\Concierge\Models\SupportSession;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Concierge\Support\SupportSessions;

/**
 * Someone the support ability allows signs in as the owner who allowed access, for as long as that access lasts. The
 * session is recorded first, then the browser session switches: a fresh session id, the support session's id kept in it.
 */
class StartSupportSession
{
    use Runnable;

    public function __construct(protected Concierge $concierge) {}

    public function handle(Member $operator, SupportGrant $grant, Request $request): SupportSession
    {
        SupportSessions::authorize($operator);

        if (SupportSessions::current() !== null) {
            Response::deny(__('End this support session before starting another.'), 'in_support_session')->authorize();
        }
        if (! $grant->isOpen()) {
            Response::deny(__('This company\'s support access has ended. Ask the owner to allow it again.'), 'no_access')->authorize();
        }
        if ((int) $grant->user_id === (int) $operator->getKey()) {
            Response::deny(__('You can\'t start a support session as yourself.'), 'self')->authorize();
        }

        $user = ConciergeModels::user()::query()->findOrFail($grant->user_id);
        if (! $user instanceof Authenticatable) {
            throw new UnsupportedConfiguration('Support sessions need an Authenticatable user model; have the model set as concierge.models.user extend Illuminate\\Foundation\\Auth\\User.');
        }
        if (! $this->concierge->account($user)->isActive()) {
            Response::deny(__('That account is deactivated.'), 'inactive')->authorize();
        }

        $session = DB::transaction(function () use ($operator, $grant): SupportSession {
            $session = SupportSession::query()->create([
                'support_grant_id' => $grant->getKey(),
                'workspace_id' => $grant->workspace_id,
                'operator_id' => $operator->getKey(),
                'user_id' => $grant->user_id,
                'started_at' => now(),
            ]);

            SupportSessionStarted::dispatch($grant->workspace_id, (int) $session->getKey(), (int) $operator->getKey(), $grant->user_id);

            return $session;
        });

        // No remember token, and a new session id, as any sign-in. The support person's own password confirmation
        // stays behind, so password.confirm routes ask again, and only the owner could answer.
        Auth::guard(config('concierge.guard'))->login($user);
        $request->session()->forget('auth.password_confirmed_at');
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $request->session()->put(SupportSessions::SESSION_KEY, $session->getKey());

        return $session;
    }
}
