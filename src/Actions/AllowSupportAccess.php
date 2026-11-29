<?php

namespace Tey\Concierge\Actions;

use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;
use Tey\Concierge\Concerns\Runnable;
use Tey\Concierge\Concierge;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Contracts\Workspace;
use Tey\Concierge\Events\SupportAccessAllowed;
use Tey\Concierge\Models\SupportGrant;
use Tey\Concierge\Support\SupportSessions;

/**
 * A workspace's owner allows support access for a number of minutes (SupportSessions::minutes). Only the owner, and
 * never from inside a support session. It replaces any access still open, so one grant at a time.
 */
class AllowSupportAccess
{
    use Runnable;

    public function __construct(protected Concierge $concierge) {}

    public function handle(Member $owner, Workspace $workspace, ?int $minutes = null): SupportGrant
    {
        if (SupportSessions::current() !== null) {
            Response::deny(__('Support access can\'t be allowed during a support session.'), 'in_support_session')->authorize();
        }

        if ((int) $this->concierge->ownerOf($workspace)?->user_id !== (int) $owner->getKey()) {
            Response::deny(__('Only the owner can allow support access.'), 'not_owner')->authorize();
        }

        return DB::transaction(function () use ($owner, $workspace, $minutes): SupportGrant {
            SupportGrant::query()->where('workspace_id', $workspace->getKey())->whereNull('revoked_at')->where('expires_at', '>', now())
                ->update(['revoked_at' => now(), 'revoked_by_id' => $owner->getKey()]);

            $grant = SupportGrant::query()->create([
                'workspace_id' => $workspace->getKey(),
                'user_id' => $owner->getKey(),
                'expires_at' => now()->addMinutes(SupportSessions::minutes($minutes)),
            ]);

            SupportAccessAllowed::dispatch((int) $workspace->getKey(), (int) $grant->getKey(), (int) $owner->getKey());

            return $grant;
        });
    }
}
