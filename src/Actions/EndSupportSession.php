<?php

namespace Tey\Concierge\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tey\Concierge\Concerns\Runnable;
use Tey\Concierge\Events\SupportSessionEnded;
use Tey\Concierge\Models\SupportSession;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Concierge\Support\SupportSessions;

/**
 * Ends the current support session and signs the support person back in as themselves, in a fresh session. `reason`
 * is `ended` when they end it; GuardSupportSession passes `expired` or `revoked`. Null outside a support session.
 */
class EndSupportSession
{
    use Runnable;

    public function handle(Request $request, string $reason = 'ended'): ?SupportSession
    {
        $session = SupportSessions::current();
        if ($session === null) {
            return null;
        }

        DB::transaction(function () use ($session, $reason): void {
            if ($session->ended_at === null) {
                $session->forceFill(['ended_at' => now(), 'end_reason' => $reason])->save();
                SupportSessionEnded::dispatch($session->workspace_id, (int) $session->getKey(), $session->operator_id, $reason);
            }
        });

        $guard = Auth::guard(config('concierge.guard'));
        $operator = ConciergeModels::user()::query()->find($session->operator_id);
        $request->session()->forget(SupportSessions::SESSION_KEY);
        $operator instanceof Authenticatable ? $guard->login($operator) : $guard->logout();
        $request->session()->regenerate();
        $request->session()->regenerateToken();

        return $session;
    }
}
