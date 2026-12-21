<?php

namespace Tey\Concierge\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tey\Concierge\Actions\LeaveWorkspace;
use Tey\Concierge\ConciergeServiceProvider;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Contracts\MembershipSource;
use Tey\Concierge\Contracts\Workspace;
use Tey\Concierge\Enums\MembershipStatus;
use Tey\Concierge\Enums\Mode;
use Tey\Concierge\Enums\WorkspaceEngine;

/**
 * Keeps the host's own "delete account" working. account_statuses.user_id
 * restricts deletion as a safety net, so when a user model is deleting:
 *
 *  - in app mode, the last active owner is refused with a validation message,
 *    so a starter kit's delete-account form shows it instead of a 500; with
 *    workspaces, so is the owner of any workspace (assertDeletable());
 *  - otherwise the user's memberships are ended and deleted, and their
 *    accounts row is deleted first.
 *
 * A SoftDeletes model is refused the same way, but keeps its accounts row on
 * a soft delete so a restore keeps the state; a force delete removes it.
 * RemoveUser authorises and deletes the row itself, so it passes through here
 * with nothing left to do.
 */
final class UserDeletionGuard
{
    /**
     * The validation key. A starter kit's delete-account form has one field,
     * the password confirmation, and shows errors on it; any other key would
     * be swallowed.
     */
    public const ERROR_KEY = 'password';

    /**
     * Listens on the configured user model's own deleting event, not a
     * wildcard: Spatie's HasRoles detaches the roles in its deleting hook,
     * and class listeners run in registration order before wildcards, so
     * registering here at boot, before the model boots, puts the owner check
     * ahead of that detach. Nothing is registered until the model is configured.
     */
    public static function register(): void
    {
        $class = config('concierge.models.user');

        if (! is_string($class) || ! is_a($class, Model::class, true) || ! is_a($class, Member::class, true)) {
            return;
        }

        Event::listen("eloquent.deleting: {$class}", function (Model&Member $user) {
            (new self)->deleting($user);
        });
    }

    public function deleting(Model&Member $user): void
    {
        $this->assertDeletable($user);

        if (method_exists($user, 'isForceDeleting') && ! $user->isForceDeleting()) {
            return;
        }

        $this->endMemberships($user);
        ConciergeModels::account()::query()->whereKey($user->getKey())->delete();
    }

    /**
     * With Concierge's workspaces, the person's memberships restrict deleting the user row, so a member who owns nothing could not delete their
     * account. Each open one is ended as if they left (LeaveWorkspace: roles and scopes go, MembershipRemoved is dispatched), then their
     * membership rows and scopes are deleted, with the rows that point at them set to null. The kit engine keeps its own team rows.
     */
    private function endMemberships(Model&Member $user): void
    {
        if (Mode::configured() !== Mode::Workspaces || WorkspaceEngine::configured() === WorkspaceEngine::Kit || ! ConciergeServiceProvider::membershipEnabled()) {
            return;
        }
        // The user row is locked first, so a membership another request adds meanwhile (an invitation accepted, whose insert needs that row) waits.
        // Run the delete-account action in a transaction to hold the lock until the user row is gone.
        DB::transaction(function () use ($user): void {
            ConciergeModels::user()::query()->whereKey($user->getKey())->lockForUpdate()->first();
            $memberships = ConciergeModels::membership()::query()->where('user_id', $user->getKey())->get();
            $model = ConciergeModels::workspace();
            foreach ($memberships as $membership) {
                if ($membership->status !== MembershipStatus::Removed) {
                    LeaveWorkspace::run($user, $model::query()->findOrFail($membership->workspace_id));
                }
            }
            $ids = $memberships->modelKeys();
            if ($ids === []) {
                return;
            }
            // Set null by hand as well as by the foreign keys, for a connection that does not enforce them.
            DB::table((new (ConciergeModels::ownership()))->getTable())->whereIn('previous_membership_id', $ids)->update(['previous_membership_id' => null]);
            DB::table((new (ConciergeModels::invitation()))->getTable())->whereIn('accepted_membership_id', $ids)->update(['accepted_membership_id' => null]);
            ConciergeModels::membershipScope()::query()->whereIn('membership_id', $ids)->delete();
            ConciergeModels::membership()::query()->whereKey($ids)->delete();
        });
    }

    /**
     * Refuses deleting the account of an owner no one else could replace: app-wide, the last active owner; with workspaces, the owner of any
     * workspace, since each workspace has exactly one. They transfer ownership (or delete the workspace) first. Concierge::assertCanDeleteAccount().
     *
     * @throws ValidationException
     */
    public function assertDeletable(Member $user): void
    {
        if (Mode::configured() === Mode::App) {
            if ($user instanceof Model && $this->isLastActiveOwner($user)) {
                throw ValidationException::withMessages([
                    self::ERROR_KEY => __('This account is the last owner; make someone else an owner before deleting it.'),
                ]);
            }

            return;
        }

        $owned = ConciergeServiceProvider::membershipEnabled() ? $this->ownedWorkspaces($user) : [];
        if ($owned !== []) {
            throw ValidationException::withMessages([
                self::ERROR_KEY => trans_choice('This account owns :workspaces; transfer ownership of that workspace or delete it before deleting the account.|This account owns :workspaces; transfer ownership of those workspaces or delete them before deleting the account.', count($owned), ['workspaces' => implode(', ', $owned)]),
            ]);
        }
    }

    /** @return list<string> the names of the workspaces the user owns */
    private function ownedWorkspaces(Member $user): array
    {
        // The starter kit's teams keep ownership on their own memberships, which the bound source reads.
        if (WorkspaceEngine::configured() === WorkspaceEngine::Kit) {
            $owned = array_filter(app(MembershipSource::class)->workspacesOf($user), fn (WorkspaceMember $member): bool => $member->owner);

            return array_values(array_map(fn (WorkspaceMember $member): string => $member->workspace->conciergeName(), $owned));
        }
        $ownerships = (new (ConciergeModels::ownership()))->getTable();
        $memberships = (new (ConciergeModels::membership()))->getTable();
        $ids = DB::table($ownerships)->join($memberships, $memberships.'.id', '=', $ownerships.'.membership_id')
            ->where($memberships.'.user_id', $user->getKey())->pluck($ownerships.'.workspace_id')->all();
        if ($ids === []) {
            return [];
        }
        $model = ConciergeModels::workspace();

        return array_values($model::query()->whereKey($ids)->get()->map(fn (Workspace $workspace): string => $workspace->conciergeName())->all());
    }

    /** An owner with no other active owner, shielded or not: looser than the policy, so RemoveUser never hits both. */
    private function isLastActiveOwner(Model&Member $user): bool
    {
        $scope = app(AppScope::class);

        if (! $scope->isOwner($user)) {
            return false;
        }

        foreach ($scope->owners() as $owner) {
            if ((int) $owner->getKey() !== (int) $user->getKey() && $scope->account($owner)->isActive()) {
                return false;
            }
        }

        return true;
    }
}
