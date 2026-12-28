<?php

namespace Tey\Concierge;

use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Bus\PendingBatch;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\PendingChain;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Spatie\Multitenancy\Contracts\IsTenant;
use Tey\Concierge\Contracts\BatchesMembershipReads;
use Tey\Concierge\Contracts\GrantPolicy;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Contracts\MembershipSource;
use Tey\Concierge\Contracts\ScopedAccess;
use Tey\Concierge\Contracts\Workspace;
use Tey\Concierge\Contracts\WorkspaceContext;
use Tey\Concierge\Data\UI\UserAvatar;
use Tey\Concierge\Data\UI\UserColumn;
use Tey\Concierge\Devices\Device;
use Tey\Concierge\Devices\DeviceSignOut;
use Tey\Concierge\Devices\SignedInDevices;
use Tey\Concierge\Enums\Mode;
use Tey\Concierge\Enums\WorkspaceEngine;
use Tey\Concierge\Exceptions\UnsupportedConfiguration;
use Tey\Concierge\Http\ConciergeRoutes;
use Tey\Concierge\Listeners\SendSecurityMail;
use Tey\Concierge\Models\Account;
use Tey\Concierge\Models\Invitation;
use Tey\Concierge\Models\Membership;
use Tey\Concierge\Models\MembershipScope;
use Tey\Concierge\Models\TenantInvitation;
use Tey\Concierge\Support\AppScope;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Concierge\Support\CurrentWorkspace;
use Tey\Concierge\Support\MailIdentity;
use Tey\Concierge\Support\MembershipDirectory;
use Tey\Concierge\Support\Roles;
use Tey\Concierge\Support\Scope;
use Tey\Concierge\Support\SessionRecentAuthentication;
use Tey\Concierge\Support\UserDeletionGuard;
use Tey\Concierge\Support\UserSessions;
use Tey\Concierge\Support\WorkspaceMember;
use Tey\Concierge\Tenancy\Rls;
use Tey\Concierge\Tenancy\Tasks\ConciergeContextTask;

class Concierge
{
    /** @var (Closure(Invitation, string): string)|null */
    protected ?Closure $invitationUrl = null;

    /** @var (Closure(TenantInvitation, string): string)|null */
    protected ?Closure $tenantInvitationUrl = null;

    /** @var (Closure(Member, TenantInvitation): mixed)|null */
    protected ?Closure $workspaceProvisioner = null;

    /** @var (Closure(Member): ?string)|null */
    protected ?Closure $avatarUrl = null;

    /** @var (Closure(Invitation): ?MailIdentity)|null */
    protected ?Closure $invitationSender = null;

    /** @var (Closure(Workspace): ?MailIdentity)|null */
    protected ?Closure $mailSender = null;

    /** @var (Closure(object, Notification): list<string>)|null */
    protected ?Closure $notificationChannels = null;

    /** @var array<string, string> */
    protected array $userColumnLabels = [];

    /** @var (Closure(Member): array<string, string|int|float|bool|null>)|null */
    protected ?Closure $userColumnValues = null;

    /** The configured mode: App (roles apply to the whole app) or Workspaces. */
    public function mode(): Mode
    {
        return Mode::configured();
    }

    public function context(): WorkspaceContext
    {
        return app(WorkspaceContext::class);
    }

    /**
     * Runs the callback inside the workspace: it is the current workspace (and permission team), and with row-level security on, the
     * callback runs in a transaction carrying the workspace's id. For queued jobs, commands and anything else outside a workspace request.
     * The previous workspace is restored afterwards, also when the callback throws. An id is looked up on the workspace model, and an unknown
     * one throws ModelNotFoundException before anything switches. A workspace that is a spatie/laravel-multitenancy tenant also becomes the
     * current tenant through its execute(), so its switch tasks run. Pass a block closure, not an arrow function: a job dispatched by an arrow
     * function is queued only once its pending dispatch is discarded, after the workspace is left. A returned pending dispatch, chain or
     * batch is therefore dispatched inside the workspace, the method returns null, and a warning names the job once per call site.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function inWorkspace(Workspace|int $workspace, Closure $callback): mixed
    {
        if (is_int($workspace)) {
            $model = ConciergeModels::workspace();
            $workspace = $model::query()->findOrFail($workspace);
        }
        // The call site, for the warning below: this method's own frame holds where it was called from, unless that was the facade.
        $caller = array_values(array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3), fn (array $frame): bool => ! str_ends_with($frame['file'] ?? '', 'Facades'.DIRECTORY_SEPARATOR.'Facade.php')))[0] ?? [];
        $site = ($caller['file'] ?? '?').':'.($caller['line'] ?? '?');
        $inside = fn (): mixed => Rls::within((int) $workspace->getKey(), fn (): mixed => $this->dispatchReturned($callback(), $site));
        $run = function () use ($workspace, $inside): mixed {
            // Entered once: when a switch task (Tenancy\Tasks\ConciergeContextTask) already made the tenant the context, a second entry would
            // outlive Spatie forgetting the tenant (a job that isn't tenant-aware, run synchronously inside), leaving the workspace current.
            $tasks = (array) config('multitenancy.switch_tenant_tasks', []);
            $entered = in_array(ConciergeContextTask::class, $tasks, true) || array_key_exists(ConciergeContextTask::class, $tasks);
            $current = $this->context()->current();
            if ($entered && $current instanceof Model && $workspace instanceof Model && $current->is($workspace) && $workspace instanceof IsTenant && $workspace->isCurrent()) {
                return $inside();
            }

            return $this->context()->run($workspace, $inside);
        };

        return $workspace instanceof IsTenant ? $workspace->execute($run) : $run();
    }

    /** @var array<string, true> the call sites that have already logged a returned pending dispatch */
    private static array $warnedSites = [];

    private function dispatchReturned(mixed $result, string $site): mixed
    {
        if (! $result instanceof PendingDispatch && ! $result instanceof PendingChain && ! $result instanceof PendingBatch) {
            return $result;
        }
        $job = match (true) {
            $result instanceof PendingDispatch => $result->getJob(),
            $result instanceof PendingChain => $result->job,
            default => $result->jobs->first(),
        };
        if ($result instanceof PendingDispatch) {
            // Queued by its destructor, here, while the workspace is still current.
            unset($result);
        } else {
            $result->dispatch();
        }
        if (! isset(self::$warnedSites[$site])) {
            self::$warnedSites[$site] = true;
            Log::warning('Concierge::inWorkspace() callback returned a pending dispatch; it was dispatched inside the workspace and inWorkspace() returns null', ['job' => is_object($job) ? $job::class : get_debug_type($job), 'site' => $site]);
        }

        return null;
    }

    /**
     * Throws a ValidationException on `password` (the field a delete-account form shows errors on) when the user's account may not be deleted
     * because they own what no one else could take over: app-wide, the last active owner; with workspaces, any workspace. A delete-account
     * action calls it before it starts; deleting the user model is refused the same way.
     *
     * @throws ValidationException
     */
    public function assertCanDeleteAccount(Member $user): void
    {
        (new UserDeletionGuard)->assertDeletable($user);
    }

    /** True once the user has confirmed two-factor (Fortify's two_factor_confirmed_at). */
    public function hasTwoFactor(Member $user): bool
    {
        return $user instanceof Model && $user->getAttribute('two_factor_confirmed_at') !== null;
    }

    /**
     * Records that the user just confirmed a two-factor code, so
     * concierge.fresh and RecentAuthentication count them as recently
     * confirmed. The proof names the user, so it never counts for another
     * account signed in on the same session. Call it from the app's own
     * two-factor confirm route.
     */
    public function confirmedTwoFactor(Member $user): void
    {
        session()->put(SessionRecentAuthentication::TWO_FACTOR_KEY, ['user' => (string) $user->getKey(), 'at' => now()->getTimestamp()]);
    }

    /**
     * The user's signed-in devices (concierge.devices), most recently seen
     * first: every session seen within the session lifetime, with this
     * request's own marked current.
     *
     * @return list<Device>
     */
    public function devicesOf(Member&Authenticatable $user): array
    {
        return SignedInDevices::list($user->getAuthIdentifier(), $this->sessionId());
    }

    /**
     * Signs one of the user's other devices out, by its Device::$id. Put the
     * route behind concierge.fresh. A remembered device also cycles the
     * user's remember-me token, so their other devices ask them to sign in
     * again next time.
     */
    public function signOutDevice(Member&Authenticatable $user, int $deviceId): DeviceSignOut
    {
        $outcome = SignedInDevices::signOut($user, $deviceId, $this->sessionId());
        if ($outcome === DeviceSignOut::SignedOut || $outcome === DeviceSignOut::SignedOutAtNextTouch) {
            SendSecurityMail::send($user, 'device_signed_out');
        }

        return $outcome;
    }

    /**
     * Signs out every device of the user's but this request's, and cycles
     * their remember-me token, in one transaction (the caller's too, such as
     * a password change). Returns how many signed-in sessions ended.
     */
    public function signOutOtherDevices(Member&Authenticatable $user): int
    {
        $ended = DB::transaction(function () use ($user): int {
            UserSessions::cycleRememberToken($user);
            if (method_exists($user, 'save')) {
                $user->save();
            }

            return SignedInDevices::endAll($user, $this->sessionId());
        });
        if ($ended > 0) {
            SendSecurityMail::send($user, 'other_devices_signed_out');
        }

        return $ended;
    }

    /** This request's session id, when it has a session. */
    private function sessionId(): ?string
    {
        $request = request();

        return $request->hasSession() ? $request->session()->getId() : null;
    }

    /**
     * Makes the workspace the user's current one for this session, as the
     * concierge.workspace middleware reads it. Refused (AuthorizationException)
     * unless the user is an active member, scoped guests included. Concierge's
     * own workspaces only: the kit engine keeps its own current team.
     */
    public function switchTo(Member $user, Workspace $workspace): void
    {
        if (WorkspaceEngine::configured() === WorkspaceEngine::Kit) {
            throw new UnsupportedConfiguration("Concierge::switchTo() remembers Concierge's own workspaces; with concierge.workspaces.engine = 'kit' the kit's current_team_id decides the current team, so switch it there.");
        }

        $this->requireActiveMembership($user, $workspace);

        app(CurrentWorkspace::class)->remember($workspace);
    }

    /**
     * Every workspace the user is an active member of, scoped guest access
     * included (WorkspaceMember::$guest), as the bound MembershipSource reads it.
     *
     * @return list<WorkspaceMember>
     */
    public function workspacesOf(Member $user): array
    {
        return app(MembershipSource::class)->workspacesOf($user);
    }

    /**
     * The user's per-account state, in both modes. Unsaved and active when
     * the user has no row yet.
     */
    public function account(Member $user): Account
    {
        return app(AppScope::class)->account($user);
    }

    public function membership(Member $user, Workspace $workspace): ?Membership
    {
        return ConciergeModels::membership()::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $user->getKey())
            ->first();
    }

    public function requireActiveMembership(Member $user, Workspace $workspace): Membership
    {
        $membership = $this->membership($user, $workspace);

        if (! $membership?->isActive()) {
            Response::deny('You are not an active member of this workspace.', 'not_member')->authorize();
        }

        return $membership;
    }

    public function ownerOf(Workspace $workspace): ?Membership
    {
        $ownership = ConciergeModels::ownership()::query()->find($workspace->getKey());

        return $ownership ? ConciergeModels::membership()::query()->find($ownership->membership_id) : null;
    }

    /**
     * Workspace mode: whether the membership holds its workspace's ownership
     * row. App-wide mode: whether the user holds the owner role.
     */
    public function isOwner(Membership|Member $subject): bool
    {
        if ($subject instanceof Member) {
            ConciergeModels::assertAppWide('isOwner() takes a Membership in workspace mode');

            return app(AppScope::class)->isOwner($subject);
        }

        return ConciergeModels::ownership()::query()
            ->whereKey($subject->workspace_id)
            ->where('membership_id', $subject->getKey())
            ->exists();
    }

    /**
     * Workspace mode: the roles a membership holds in its workspace. App-wide
     * mode: the roles a user holds in the app.
     *
     * @return list<string>
     */
    public function roleNames(Membership|Member $subject): array
    {
        if ($subject instanceof Member) {
            ConciergeModels::assertAppWide('roleNames() takes a Membership in workspace mode');

            return app(AppScope::class)->roleNames($subject);
        }

        $membership = $subject;
        $user = $membership->user;

        return $this->context()->run(
            $membership->workspace,
            fn () => Roles::sort($user->roles()->pluck('name')->all()),
            [$user],
        );
    }

    /**
     * Whether the membership is a scoped guest: it joined through a scoped
     * invitation and reaches only the records it is scoped to. Full members
     * who also hold scopes are not guests.
     */
    public function isScopedGuest(Membership $membership): bool
    {
        return $membership->guest === true;
    }

    /**
     * The membership's active scopes, oldest first.
     *
     * @return Collection<int, MembershipScope>
     */
    public function scopes(Membership $membership): Collection
    {
        return $membership->scopes()->whereNull('revoked_at')->orderBy('id')->get();
    }

    /** The membership's active scope for exactly this record, if any. */
    public function scopeFor(Membership $membership, Model|Scope $record): ?MembershipScope
    {
        $scope = Scope::of($record);

        return $membership->scopes()
            ->whereNull('revoked_at')
            ->where('scope_type', $scope->type)
            ->where('scope_id', $scope->id)
            ->first();
    }

    public function scopedTo(Membership $membership, Model|Scope $record): bool
    {
        return $this->scopeFor($membership, $record) !== null;
    }

    /**
     * The bound ScopedAccess, for code outside HTTP such as an MCP tool or a
     * job: allowsScoped($user, $record) answers the same question as the
     * concierge.scoped middleware.
     */
    public function scopedAccess(): ScopedAccess
    {
        return app(ScopedAccess::class);
    }

    public function allowsScoped(Member $user, Model $record, ?Workspace $workspace = null): bool
    {
        return $this->scopedAccess()->allows($user, $record, $workspace);
    }

    /**
     * A fresh read snapshot for rendering one page; never cached here.
     *
     * @param  iterable<Membership>  $memberships
     */
    public function directory(Workspace $workspace, Member $actor, iterable $memberships = []): MembershipDirectory
    {
        return MembershipDirectory::load($this, $workspace, $actor, $memberships);
    }

    /**
     * The bound grant policy, batched through the directory when it opts in;
     * custom policies that do not opt in are returned untouched.
     */
    public function policyFor(MembershipDirectory $directory): GrantPolicy
    {
        /** @var GrantPolicy $policy hosts may rebind this to a custom policy */
        $policy = app(GrantPolicy::class);

        return $policy instanceof BatchesMembershipReads ? $policy->usingDirectory($directory) : $policy;
    }

    /** @param  Closure(Invitation, string): string  $callback */
    public function invitationUrlUsing(?Closure $callback): static
    {
        $this->invitationUrl = $callback;

        return $this;
    }

    /**
     * The link an invitation email carries: the app's own from
     * invitationUrlUsing(), else concierge's invitation page when its routes
     * are on, else null and nothing is emailed.
     */
    public function invitationUrl(Invitation $invitation, #[SensitiveParameter] string $token): ?string
    {
        return $this->invitationUrl ? ($this->invitationUrl)($invitation, $token) : ConciergeRoutes::invitationUrl($token);
    }

    public function deliversInvitations(): bool
    {
        return ($this->invitationUrl !== null || ConciergeRoutes::linksInvitations()) && config('concierge.invitations.deliver', true);
    }

    /** @param  Closure(TenantInvitation, string): string  $callback */
    /**
     * Who workspace invitations come from: the callback is given the
     * invitation and returns a MailIdentity (sender, reply-to, sign-off,
     * timezone), or null for the app's mail defaults. An app with per-workspace
     * mail settings fills it from them. Null clears it.
     *
     * @param  (Closure(Invitation): ?MailIdentity)|null  $callback
     */
    public function invitationSenderUsing(?Closure $callback): static
    {
        $this->invitationSender = $callback;

        return $this;
    }

    /** The invitation's sender: invitationSenderUsing()'s, else mailSenderUsing()'s for its workspace, else null. */
    public function invitationSender(Invitation $invitation): ?MailIdentity
    {
        if ($this->invitationSender !== null) {
            return ($this->invitationSender)($invitation);
        }
        $workspace = $invitation->workspace_id === null ? null : $invitation->workspace;

        return $workspace instanceof Workspace ? $this->mailSender($workspace) : null;
    }

    /**
     * Who the mail Concierge sends on a workspace's behalf comes from (membership mail, and invitations unless invitationSenderUsing() says
     * otherwise): the callback is given the workspace and returns a MailIdentity, or null for the app's mail defaults. Null clears it.
     *
     * @param  (Closure(Workspace): ?MailIdentity)|null  $callback
     */
    public function mailSenderUsing(?Closure $callback): static
    {
        $this->mailSender = $callback;

        return $this;
    }

    public function mailSender(Workspace $workspace): ?MailIdentity
    {
        return $this->mailSender === null ? null : ($this->mailSender)($workspace);
    }

    /**
     * The channels Concierge's notifications to a person go out on: the callback is given the notifiable and the notification (its
     * notificationCategory() names its group) and returns Laravel channel names, so the app's notification preferences decide. Without
     * one, mail. Null clears it.
     *
     * @param  (Closure(object, Notification): list<string>)|null  $callback
     */
    public function notificationChannelsUsing(?Closure $callback): static
    {
        $this->notificationChannels = $callback;

        return $this;
    }

    /** @return list<string> */
    public function notificationChannels(object $notifiable, Notification $notification): array
    {
        return $this->notificationChannels === null ? ['mail'] : ($this->notificationChannels)($notifiable, $notification);
    }

    public function tenantInvitationUrlUsing(?Closure $callback): static
    {
        $this->tenantInvitationUrl = $callback;

        return $this;
    }

    public function tenantInvitationUrl(TenantInvitation $invitation, #[SensitiveParameter] string $token): ?string
    {
        return $this->tenantInvitationUrl ? ($this->tenantInvitationUrl)($invitation, $token) : null;
    }

    public function deliversTenantInvitations(): bool
    {
        return $this->tenantInvitationUrl !== null && config('concierge.invitations.deliver', true);
    }

    /**
     * How the host creates the (saved) workspace an accepted tenant invitation
     * provisions. Runs inside the acceptance transaction; the invitee is then
     * established as its owner.
     *
     * @param  (Closure(Member, TenantInvitation): mixed)|null  $callback
     */
    public function provisionWorkspaceUsing(?Closure $callback): static
    {
        $this->workspaceProvisioner = $callback;

        return $this;
    }

    /** @return (Closure(Member, TenantInvitation): mixed)|null */
    public function workspaceProvisioner(): ?Closure
    {
        return $this->workspaceProvisioner;
    }

    /**
     * Where the host keeps a user's photo, for the avatar on the people pages.
     * Return null for a user without one and the initials are shown instead.
     * Concierge never asks an outside service such as Gravatar.
     *
     * @param  (Closure(Member): ?string)|null  $callback
     */
    public function avatarUsing(?Closure $callback): static
    {
        $this->avatarUrl = $callback;

        return $this;
    }

    public function avatar(Member $user): UserAvatar
    {
        $url = $this->avatarUrl ? ($this->avatarUrl)($user) : null;

        return UserAvatar::of($user->getKey(), $user->conciergeDisplayName(), $user->conciergeEmail(), $url);
    }

    /**
     * Adds the app's own fields to each row of the Users page. The labels name
     * the columns, keyed by field; the callback returns the values for a user,
     * keyed the same way. Keys it leaves out render empty, and keys it adds
     * beyond the labels are not sent.
     *
     * @param  array<string, string>  $labels
     * @param  Closure(Member): array<string, string|int|float|bool|null>  $values
     */
    public function userColumns(array $labels, Closure $values): static
    {
        $this->userColumnLabels = $labels;
        $this->userColumnValues = $values;

        return $this;
    }

    /** @return list<UserColumn> */
    public function userColumnDefinitions(): array
    {
        return array_map(
            static fn (string $key, string $label) => new UserColumn($key, $label),
            array_keys($this->userColumnLabels),
            array_values($this->userColumnLabels),
        );
    }

    /**
     * The values of the app's columns for one user, for UserRow::$columns.
     *
     * @return array<string, string|int|float|bool|null>
     */
    public function userColumnValues(Member $user): array
    {
        if ($this->userColumnValues === null) {
            return [];
        }

        $values = ($this->userColumnValues)($user);

        return array_map(
            static fn (string $key) => $values[$key] ?? null,
            array_combine(array_keys($this->userColumnLabels), array_keys($this->userColumnLabels)),
        );
    }
}
