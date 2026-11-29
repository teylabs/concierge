<?php

namespace Tey\Concierge\Actions;

use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;
use Tey\Concierge\Concerns\Runnable;
use Tey\Concierge\Concierge;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Events\SupportAccessRevoked;
use Tey\Concierge\Events\SupportSessionEnded;
use Tey\Concierge\Models\SupportGrant;
use Tey\Concierge\Support\ConciergeModels;

/**
 * The owner ends support access before it expires. A session still running under it is marked ended at once, and
 * the support person's next request finds it so and is signed back in as themselves (GuardSupportSession).
 */
class RevokeSupportAccess
{
    use Runnable;

    public function __construct(protected Concierge $concierge) {}

    public function handle(Member $owner, SupportGrant $grant): SupportGrant
    {
        $workspace = ConciergeModels::workspace()::query()->findOrFail($grant->workspace_id);
        if ((int) $this->concierge->ownerOf($workspace)?->user_id !== (int) $owner->getKey()) {
            Response::deny(__('Only the owner can end support access.'), 'not_owner')->authorize();
        }

        if ($grant->revoked_at !== null) {
            return $grant;
        }

        return DB::transaction(function () use ($owner, $grant): SupportGrant {
            $grant->forceFill(['revoked_at' => now(), 'revoked_by_id' => $owner->getKey()])->save();

            foreach ($grant->sessions()->whereNull('ended_at')->get() as $session) {
                $session->forceFill(['ended_at' => now(), 'end_reason' => 'revoked'])->save();
                SupportSessionEnded::dispatch($grant->workspace_id, (int) $session->getKey(), $session->operator_id, 'revoked');
            }

            SupportAccessRevoked::dispatch($grant->workspace_id, (int) $grant->getKey(), (int) $owner->getKey());

            return $grant;
        });
    }
}
