<?php

namespace Tey\Concierge\Listeners;

use Illuminate\Auth\Events\Logout;
use Tey\Concierge\Events\SupportSessionEnded;
use Tey\Concierge\Support\SupportSessions;

/**
 * Signing out during a support session ends it as `signed_out`, so the record shows when it stopped, and drops it from
 * the browser session, so a later request can't end it again and sign the support person back in.
 */
class EndSupportSessionOnLogout
{
    public function handle(Logout $event): void
    {
        $session = SupportSessions::current();
        if ($session === null) {
            return;
        }

        if ($session->ended_at === null) {
            $session->forceFill(['ended_at' => now(), 'end_reason' => 'signed_out'])->save();
            SupportSessionEnded::dispatch($session->workspace_id, (int) $session->getKey(), $session->operator_id, 'signed_out');
        }

        request()->session()->forget(SupportSessions::SESSION_KEY);
    }
}
