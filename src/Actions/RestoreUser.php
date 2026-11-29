<?php

namespace Tey\Concierge\Actions;

use Illuminate\Auth\Access\Response;
use Tey\Concierge\Concerns\Runnable;
use Tey\Concierge\Contracts\AccountPolicy;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Enums\AccountStatus;
use Tey\Concierge\Events\UserRestored;
use Tey\Concierge\Models\Account;
use Tey\Concierge\Support\ManagedAccount;
use Tey\Concierge\Support\SupportSessions;

/**
 * Reverses DeactivateUser: sign-in works again, the roles are as the user left
 * them, API tokens that were blocked work again, and no invitation is sent.
 * The same guards apply as for deactivating.
 */
class RestoreUser
{
    use Runnable;

    public function __construct(protected AccountPolicy $policy) {}

    public function handle(Member $actor, Member $user): Account
    {
        SupportSessions::refuseAccessChanges();

        return ManagedAccount::mutate($actor, $user, function (Account $actorAccount, ?Account $account) use ($actor, $user) {
            /** @var Account $account */
            $this->authorize($actor, $user, $account);

            $account->forceFill([
                'status' => AccountStatus::Active,
                'deactivated_at' => null,
                'deactivated_by_id' => null,
                'deactivation_reason' => null,
            ])->save();

            UserRestored::dispatch((int) $user->getKey(), $actor->getKey());

            return $account;
        });
    }

    /**
     * Every rule the action applies, without the write: the AccountPolicy's
     * rank, self, last-owner and AccountGuard rules, then the state the account
     * is in. handle() passes the locked row, so the rules see what it is about
     * to write; a dry run or a caller checking first passes the row it read.
     */
    public function authorize(Member $actor, Member $user, Account $account): void
    {
        $this->policy->authorizeManagement($actor, $user)->authorize();

        if ($account->isActive()) {
            Response::deny(__('That account is not deactivated.'), 'not_deactivated')->authorize();
        }
    }
}
