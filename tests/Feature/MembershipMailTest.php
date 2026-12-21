<?php

use Illuminate\Events\Dispatcher;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tey\Concierge\Actions\ChangeMemberRoles;
use Tey\Concierge\Actions\InviteMember;
use Tey\Concierge\Actions\LeaveWorkspace;
use Tey\Concierge\Actions\ReinstateMembership;
use Tey\Concierge\Actions\RemoveMembership;
use Tey\Concierge\Actions\SuspendMembership;
use Tey\Concierge\Actions\TransferOwnership;
use Tey\Concierge\Concierge;
use Tey\Concierge\Events\MembershipRemoved;
use Tey\Concierge\Jobs\DeliverInvitation;
use Tey\Concierge\Listeners\SendMembershipMail;
use Tey\Concierge\Notifications\InvitationAcceptedNotification;
use Tey\Concierge\Notifications\InvitationNotification;
use Tey\Concierge\Notifications\MemberRolesChangedNotification;
use Tey\Concierge\Notifications\MembershipReinstatedNotification;
use Tey\Concierge\Notifications\MembershipRemovedNotification;
use Tey\Concierge\Notifications\MembershipSuspendedNotification;
use Tey\Concierge\Notifications\OwnershipTransferredNotification;
use Tey\Concierge\Support\GrantSet;
use Tey\Concierge\Support\MailIdentity;

beforeEach(function () {
    $this->owner = host_user('owner');
    $this->acme = host_workspace('Acme', $this->owner);
    $this->alice = host_user('alice');
    $this->membership = join_as($this->acme, $this->owner, $this->alice, ['presenter']);
    config()->set('concierge.notifications.membership', true);
    SendMembershipMail::register();
    Notification::fake();
});

it('listens only with notifications.membership on, off by default', function () {
    expect(config()->get('concierge.notifications.membership'))->toBeTrue();
    $dispatcher = new Dispatcher(app());
    Event::swap($dispatcher);

    config()->set('concierge.notifications.membership', false);
    SendMembershipMail::register();
    expect($dispatcher->hasListeners(MembershipRemoved::class))->toBeFalse();

    config()->set('concierge.notifications.membership', true);
    SendMembershipMail::register();
    expect($dispatcher->hasListeners(MembershipRemoved::class))->toBeTrue()
        ->and(require __DIR__.'/../../config/concierge.php')->toHaveKey('notifications.membership', false);
});

it('tells a member when their roles change, they are suspended with a reason, reinstated or removed', function () {
    ChangeMemberRoles::run($this->owner, $this->membership, new GrantSet(['admin']));
    SuspendMembership::run($this->owner, $this->membership->fresh(), 'Unpaid invoice');
    ReinstateMembership::run($this->owner, $this->membership->fresh());
    RemoveMembership::run($this->owner, $this->membership->fresh());

    Notification::assertSentTo($this->alice, MemberRolesChangedNotification::class, function (MemberRolesChangedNotification $n) {
        $mail = $n->toMail($this->alice);

        return $n->roles === ['Admin'] && $n->notificationCategory() === 'membership'
            && $mail->subject === 'Your role in Acme changed' && $mail->introLines === ['Your role in Acme is now Admin.'];
    });
    Notification::assertSentTo($this->alice, MembershipSuspendedNotification::class, fn (MembershipSuspendedNotification $n) => $n->toMail($this->alice)->introLines === ['Your access to Acme is suspended until someone there reinstates it.', 'Reason: Unpaid invoice']);
    Notification::assertSentTo($this->alice, MembershipReinstatedNotification::class);
    Notification::assertSentTo($this->alice, MembershipRemovedNotification::class, fn (MembershipRemovedNotification $n) => $n->toMail($this->alice)->subject === 'You were removed from Acme');
    Notification::assertNotSentTo($this->owner, MembershipRemovedNotification::class);
});

it('sends nothing to someone who made the change themselves', function () {
    LeaveWorkspace::run($this->alice, $this->acme);

    Notification::assertNothingSentTo($this->alice);
});

it('tells the new owner of a transfer, and the inviter when an invitation is accepted', function () {
    $bob = host_user('bob');
    join_as($this->acme, $this->owner, $bob);
    ChangeMemberRoles::run($this->owner, $this->membership, new GrantSet(['admin']));
    confirm_recent_authentication();
    TransferOwnership::run($this->owner, $this->membership->fresh());

    Notification::assertSentTo($this->owner, InvitationAcceptedNotification::class, function (InvitationAcceptedNotification $n) {
        return $n->notificationCategory() === 'people' && $n->toMail($this->owner)->introLines === ['Bob (bob@example.test) accepted your invitation to Acme.'];
    });
    Notification::assertSentTo($this->alice, OwnershipTransferredNotification::class, fn (OwnershipTransferredNotification $n) => $n->toRecipient && $n->toMail($this->alice)->subject === 'You now own Acme');
    // The previous owner made the transfer, so hears nothing; the side who didn't act hears of it.
    Notification::assertNotSentTo($this->owner, OwnershipTransferredNotification::class);
    expect((new OwnershipTransferredNotification('Acme', 'Alice', false))->toMail($this->owner)->subject)->toBe('Ownership of Acme moved to Alice');
});

it('sends as the workspace through mailSenderUsing, invitations too, and on the channels the app picks', function () {
    $concierge = app(Concierge::class);
    $concierge->mailSenderUsing(fn ($workspace) => new MailIdentity('hello@acme.test', $workspace->conciergeName(), 'office@acme.test', 'The Acme team'));
    $concierge->notificationChannelsUsing(fn (object $notifiable, $notification) => $notification->notificationCategory() === 'membership' ? ['mail', 'database'] : []);

    RemoveMembership::run($this->owner, $this->membership);

    Notification::assertSentTo($this->alice, MembershipRemovedNotification::class, function (MembershipRemovedNotification $n) {
        $mail = $n->toMail($this->alice);

        return $n->via($this->alice) === ['mail', 'database'] && $mail->from === ['hello@acme.test', 'Acme'] && $mail->replyTo === [['office@acme.test', null]]
            && $mail->salutation === 'The Acme team' && $n->toArray($this->alice)['category'] === 'membership';
    });

    expect($concierge->invitationSender(InviteMember::run($this->owner, $this->acme, 'carol@example.test', new GrantSet(['presenter']))->invitation)?->fromAddress)->toBe('hello@acme.test');
    $concierge->invitationSenderUsing(fn () => new MailIdentity('invites@acme.test'));
    expect($concierge->invitationSender(InviteMember::run($this->owner, $this->acme, 'dave@example.test', new GrantSet(['presenter']))->invitation)?->fromAddress)->toBe('invites@acme.test');
});

it('gives the mail layout the workspace\'s name for its header, and still renders with Laravel\'s own layout', function () {
    $mail = (new MembershipRemovedNotification('Acme'))->toMail($this->alice);
    $invitation = (new InvitationNotification('Acme', 'https://example.test/i', now()))->toMail($this->alice);

    expect($mail->viewData)->toBe(['workspaceName' => 'Acme', 'workspaceId' => null])
        ->and($invitation->viewData)->toBe(['workspaceName' => 'Acme', 'workspaceId' => null])
        ->and((string) $mail->render())->toContain('You no longer have access to Acme.');
});

it('gives the mail layout the workspace itself, so two workspaces with one name stay apart', function () {
    $twin = host_workspace('Acme', host_user('twin-owner'));
    RemoveMembership::run($this->owner, $this->membership);
    $issued = InviteMember::run($this->owner, $this->acme, 'carol@example.test', new GrantSet(['presenter']));
    app(Concierge::class)->invitationUrlUsing(fn ($invitation, string $token) => 'https://example.test/i/'.$token);
    (new DeliverInvitation($issued->invitation->id, $issued->invitation->generation, $issued->token))->handle(app(Concierge::class));

    Notification::assertSentTo($this->alice, MembershipRemovedNotification::class, fn (MembershipRemovedNotification $n) => $n->toMail($this->alice)->viewData['workspaceId'] === $this->acme->id
        && $n->toArray($this->alice)['workspaceId'] === $this->acme->id);
    Notification::assertSentOnDemand(InvitationNotification::class, fn (InvitationNotification $n) => $n->toMail(new AnonymousNotifiable)->viewData['workspaceId'] === $this->acme->id);
    expect($twin->id)->not->toBe($this->acme->id);
});
