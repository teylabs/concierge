<?php

namespace Tey\Concierge\Listeners;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tey\Concierge\Concierge;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Contracts\Workspace;
use Tey\Concierge\Enums\AcceptanceOutcome;
use Tey\Concierge\Events\InvitationAccepted;
use Tey\Concierge\Events\MemberRolesChanged;
use Tey\Concierge\Events\MembershipReinstated;
use Tey\Concierge\Events\MembershipRemoved;
use Tey\Concierge\Events\MembershipSuspended;
use Tey\Concierge\Events\OwnershipTransferred;
use Tey\Concierge\Models\Membership;
use Tey\Concierge\Notifications\InvitationAcceptedNotification;
use Tey\Concierge\Notifications\MemberRolesChangedNotification;
use Tey\Concierge\Notifications\MembershipNotification;
use Tey\Concierge\Notifications\MembershipReinstatedNotification;
use Tey\Concierge\Notifications\MembershipRemovedNotification;
use Tey\Concierge\Notifications\MembershipSuspendedNotification;
use Tey\Concierge\Notifications\OwnershipTransferredNotification;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Concierge\Support\MailIdentity;

/**
 * Membership mail (notifications.membership, off by default so an upgrading app sends nothing new): the person a change is about hears of it,
 * unless they made it themselves. Roles changed, removed, suspended, reinstated, and ownership transferred (both sides) go to the member; an
 * accepted invitation goes to whoever sent it, app-wide invitations included.
 */
final class SendMembershipMail
{
    public static function register(): void
    {
        if (! config('concierge.notifications.membership', false)) {
            return;
        }
        Event::listen([MemberRolesChanged::class, MembershipRemoved::class, MembershipSuspended::class, MembershipReinstated::class, OwnershipTransferred::class, InvitationAccepted::class], [self::class, 'handle']);
    }

    public function handle(MemberRolesChanged|MembershipRemoved|MembershipSuspended|MembershipReinstated|OwnershipTransferred|InvitationAccepted $event): void
    {
        // An app-wide invitation has no workspace: its acceptance is told as the app, with the app's mail defaults.
        if ($event->workspaceId === null) {
            if ($event instanceof InvitationAccepted) {
                $this->accepted($event, (string) config('app.name'), null);
            }

            return;
        }
        $workspace = ConciergeModels::workspace()::query()->find($event->workspaceId);
        if (! $workspace instanceof Workspace) {
            return;
        }
        $sender = app(Concierge::class)->mailSender($workspace);
        $name = $workspace->conciergeName();

        match (true) {
            $event instanceof MemberRolesChanged => $this->notify($event->membershipId, $event->actorId, new MemberRolesChangedNotification($name, array_map(self::label(...), $event->roles), $sender)),
            $event instanceof MembershipRemoved => $this->notify($event->membershipId, $event->actorId, new MembershipRemovedNotification($name, $sender)),
            $event instanceof MembershipSuspended => $this->notify($event->membershipId, $event->actorId, new MembershipSuspendedNotification($name, $this->membership($event->membershipId)?->suspension_reason, $sender)),
            $event instanceof MembershipReinstated => $this->notify($event->membershipId, $event->actorId, new MembershipReinstatedNotification($name, $sender)),
            $event instanceof OwnershipTransferred => $this->transferred($event, $name, $sender),
            default => $this->accepted($event, $name, $sender),
        };
    }

    private function transferred(OwnershipTransferred $event, string $name, ?MailIdentity $sender): void
    {
        $newOwner = $this->membership($event->toMembershipId)?->user;
        if (! $newOwner instanceof Member) {
            return;
        }
        $this->notify($event->toMembershipId, $event->actorId, new OwnershipTransferredNotification($name, $newOwner->conciergeDisplayName(), true, $sender));
        $this->notify($event->fromMembershipId, $event->actorId, new OwnershipTransferredNotification($name, $newOwner->conciergeDisplayName(), false, $sender));
    }

    private function accepted(InvitationAccepted $event, string $name, ?MailIdentity $sender): void
    {
        $invitation = ConciergeModels::invitation()::query()->find($event->invitationId);
        $inviter = $invitation?->inviter;
        $member = ConciergeModels::user()::query()->find($event->userId);
        if ($event->outcome !== AcceptanceOutcome::Joined->value || ! $inviter instanceof Model || ! method_exists($inviter, 'notify') || ! $member instanceof Member || $inviter->is($member)) {
            return;
        }
        $notification = new InvitationAcceptedNotification($name, $member->conciergeDisplayName(), $member->conciergeEmail(), $sender);
        $notification->workspaceId = $event->workspaceId;
        $inviter->notify($notification);
    }

    /** Sends to the membership's person, unless they made the change themselves. */
    private function notify(int $membershipId, ?int $actorId, MembershipNotification $notification): void
    {
        $membership = $this->membership($membershipId);
        $user = $membership?->user;
        $notification->workspaceId = $membership?->workspace_id;
        if ($user instanceof Model && method_exists($user, 'notify') && $user->getKey() !== $actorId) {
            $user->notify($notification);
        }
    }

    private function membership(int $id): ?Membership
    {
        return ConciergeModels::membership()::query()->find($id);
    }

    private static function label(string $role): string
    {
        $label = config('concierge.roles.'.$role.'.label');

        return is_string($label) ? __($label) : Str::headline($role);
    }
}
