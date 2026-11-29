<?php

namespace Tey\Concierge\Actions;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Tey\Concierge\Concerns\Runnable;
use Tey\Concierge\Concierge;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Enums\AcceptanceOutcome;
use Tey\Concierge\Enums\AccountStatus;
use Tey\Concierge\Enums\InvitationState;
use Tey\Concierge\Enums\InvitationStatus;
use Tey\Concierge\Enums\MembershipStatus;
use Tey\Concierge\Events\InvitationAccepted;
use Tey\Concierge\Events\ScopeAccepted;
use Tey\Concierge\Exceptions\InvitationRejected;
use Tey\Concierge\Models\Account;
use Tey\Concierge\Models\Invitation;
use Tey\Concierge\Models\Membership;
use Tey\Concierge\Support\Acceptance;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Concierge\Support\InvitationRules;
use Tey\Concierge\Support\Locks;
use Tey\Concierge\Support\Roles;
use Tey\Concierge\Support\Scope;
use Tey\Concierge\Support\SupportSessions;

/**
 * Authoritative acceptance. A rejection throws and writes nothing. An
 * invitation with no workspace_id is app-wide and grants roles to the user's
 * account instead of creating a membership.
 *
 * A scoped invitation adds its record to the user's membership: an active
 * member (full or guest) keeps their membership and gains the scope; anyone
 * else gets a guest membership holding only the invitation's scoped roles.
 * An unscoped invitation accepted by a guest makes them a full member. A
 * scoped invitation whose record no longer exists (deleted, or its type no
 * longer resolves) is refused with `scope_missing` and writes nothing.
 */
class AcceptInvitation
{
    use Runnable;

    public function __construct(protected Concierge $concierge) {}

    public function handle(Member $user, #[SensitiveParameter] string $token): Acceptance
    {
        SupportSessions::refuseAccessChanges();
        $hash = Invitation::hashToken($token);

        $invitation = ConciergeModels::invitation()::query()->where('token_hash', $hash)->first(['id', 'workspace_id'])
            ?? throw new InvitationRejected(InvitationState::Invalid);

        if ($invitation->isAppWide()) {
            return $this->acceptAppWide($user, $hash);
        }

        $workspaceId = $invitation->workspace_id;

        return DB::transaction(function () use ($user, $hash, $workspaceId) {
            $workspace = Locks::workspace($workspaceId);

            $membership = ConciergeModels::membership()::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            $invitation = ConciergeModels::invitation()::query()
                ->where('token_hash', $hash)
                ->where('workspace_id', $workspace->getKey())
                ->lockForUpdate()
                ->first() ?? throw new InvitationRejected(InvitationState::Invalid);

            if ($invitation->status === InvitationStatus::Accepted
                && (int) $invitation->accepted_by_id === (int) $user->getKey()
                && $membership?->isActive()) {
                return new Acceptance($membership, AcceptanceOutcome::AlreadyMember);
            }

            $state = InvitationRules::evaluate($invitation, $user, $membership, $workspace);

            if ($state !== null && $state !== InvitationState::AlreadyMember) {
                throw new InvitationRejected($state);
            }

            // The record may have been deleted since the invitation was sent. Refused before
            // anything is written; the invitation stays pending for a manager to revoke.
            if ($invitation->isScoped() && ! $this->scopeExists($invitation->scope())) {
                Response::deny(__('What this invitation was for no longer exists.'), 'scope_missing')->authorize();
            }

            InvitationRules::verifyInvitedEmail($invitation->email, $user);

            if ($state === InvitationState::AlreadyMember) {
                return $this->consume($invitation, $membership, $user, AcceptanceOutcome::AlreadyMember);
            }

            $scope = $invitation->scope();

            if ($scope !== null && $membership?->isActive()) {
                // Full members keep their roles; a guest adds the invitation's scoped roles to theirs.
                if ($membership->guest) {
                    $this->concierge->context()->run(
                        $workspace,
                        fn () => $user->syncRoles(Roles::resolve(array_values(array_unique([
                            ...$user->roles()->pluck('name')->map(fn ($name) => (string) $name)->all(),
                            ...$invitation->roleNames(),
                        ])))),
                        [$user],
                    );
                }

                $this->grantScope($membership, $invitation, $scope);

                return $this->consume($invitation, $membership, $user, AcceptanceOutcome::Joined);
            }

            $membership ??= ConciergeModels::membership()::make([
                'workspace_id' => $workspace->getKey(),
                'user_id' => $user->getKey(),
            ]);

            $membership->forceFill([
                'status' => MembershipStatus::Active,
                'guest' => $scope !== null,
                'invitation_id' => $invitation->getKey(),
                'joined_at' => $membership->isActive() ? $membership->joined_at : now(),
                'suspended_at' => null,
                'suspended_by_id' => null,
                'suspension_reason' => null,
                'removed_at' => null,
                'removed_by_id' => null,
            ])->save();

            $this->concierge->context()->run(
                $workspace,
                fn () => $user->syncRoles(Roles::resolve($invitation->roleNames())),
                [$user],
            );

            if ($scope !== null) {
                $this->grantScope($membership, $invitation, $scope);
            }

            return $this->consume($invitation, $membership, $user, AcceptanceOutcome::Joined);
        });
    }

    /** Whether the scoped record still exists: its type resolves to a model and a row has its key. */
    protected function scopeExists(Scope $scope): bool
    {
        $class = Relation::getMorphedModel($scope->type) ?? $scope->type;

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return false;
        }

        return $class::query()->whereKey($scope->id)->exists();
    }

    protected function grantScope(Membership $membership, Invitation $invitation, Scope $scope): void
    {
        $record = ConciergeModels::membershipScope()::query()->create([
            'membership_id' => $membership->getKey(),
            'scope_type' => $scope->type,
            'scope_id' => $scope->id,
            'active' => true,
            'invitation_id' => $invitation->getKey(),
            'invited_by_id' => $invitation->inviter_id,
            'accepted_at' => now(),
        ]);

        ScopeAccepted::dispatch(
            (int) $membership->workspace_id,
            (int) $membership->getKey(),
            (int) $record->getKey(),
            $scope->type,
            $scope->id,
            (int) $membership->user_id,
            (int) $invitation->getKey(),
        );
    }

    protected function consume(Invitation $invitation, Membership $membership, Member $user, AcceptanceOutcome $outcome): Acceptance
    {
        $invitation->forceFill([
            'status' => InvitationStatus::Accepted,
            'pending_key' => null,
            'accepted_at' => now(),
            'accepted_by_id' => $user->getKey(),
            'accepted_with_other_email' => InvitationRules::otherEmail($invitation, $user),
            'accepted_membership_id' => $membership->getKey(),
        ])->save();

        InvitationAccepted::dispatch(
            $invitation->workspace_id,
            $invitation->getKey(),
            $membership->getKey(),
            $user->getKey(),
            $outcome->value,
        );

        return new Acceptance($membership, $outcome);
    }

    /**
     * App-wide: the lock root is the user's account row (created here when
     * missing), then the invitation row. The roles are granted directly, with
     * Spatie teams off. Already a member only means this same invitation was
     * accepted by this user before; a user who has an account and roles is
     * never invited (see InviteUser), so there is nothing else to short-cut.
     */
    protected function acceptAppWide(Member $user, string $hash): Acceptance
    {
        return DB::transaction(function () use ($user, $hash) {
            $account = Locks::accounts([(int) $user->getKey()])[(int) $user->getKey()];

            $invitation = ConciergeModels::invitation()::query()
                ->where('token_hash', $hash)
                ->whereNull('workspace_id')
                ->lockForUpdate()
                ->first() ?? throw new InvitationRejected(InvitationState::Invalid);

            if ($invitation->status === InvitationStatus::Accepted
                && (int) $invitation->accepted_by_id === (int) $user->getKey()
                && $account->isActive()) {
                return new Acceptance(null, AcceptanceOutcome::AlreadyMember, $account);
            }

            $state = InvitationRules::evaluateAppWide($invitation, $user, $account);

            if ($state !== null) {
                throw new InvitationRejected($state);
            }

            InvitationRules::verifyInvitedEmail($invitation->email, $user);

            $account->forceFill([
                'status' => AccountStatus::Active,
                'invitation_id' => $invitation->getKey(),
                'joined_at' => now(),
            ])->save();

            $user->syncRoles(Roles::resolve($invitation->roleNames()));

            $invitation->forceFill([
                'status' => InvitationStatus::Accepted,
                'pending_key' => null,
                'accepted_at' => now(),
                'accepted_by_id' => $user->getKey(),
                'accepted_with_other_email' => InvitationRules::otherEmail($invitation, $user),
            ])->save();

            InvitationAccepted::dispatch(null, $invitation->getKey(), null, (int) $user->getKey(), AcceptanceOutcome::Joined->value);

            return new Acceptance(null, AcceptanceOutcome::Joined, $account);
        });
    }
}
