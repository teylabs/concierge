<?php

use Illuminate\Support\Facades\Notification;
use Tey\Concierge\Listeners\SendMembershipMail;
use Tey\Concierge\Notifications\InvitationAcceptedNotification;

it('tells the inviter when an app-wide invitation is accepted, as the app', function () {
    config()->set('concierge.notifications.membership', true);
    SendMembershipMail::register();
    Notification::fake();
    $owner = app_owner();

    join_app($owner, 'alice');

    Notification::assertSentTo($owner, InvitationAcceptedNotification::class, fn (InvitationAcceptedNotification $n) => $n->workspaceName === config('app.name')
        && $n->sender === null && $n->toMail($owner)->introLines === ['Alice (alice@example.test) accepted your invitation to '.config('app.name').'.']);
});
