<?php

namespace Tey\Concierge\Notifications;

use Tey\Concierge\Support\MailIdentity;

/** Sent to the person who sent the invitation. */
class InvitationAcceptedNotification extends MembershipNotification
{
    public function __construct(string $workspaceName, public string $memberName, public string $memberEmail, ?MailIdentity $sender = null)
    {
        parent::__construct($workspaceName, $sender);
    }

    public function notificationCategory(): string
    {
        return 'people';
    }

    protected function subject(): string
    {
        return __(':name joined :workspace', ['name' => $this->memberName, 'workspace' => $this->workspaceName]);
    }

    protected function lines(): array
    {
        return [__(':name (:email) accepted your invitation to :workspace.', ['name' => $this->memberName, 'email' => $this->memberEmail, 'workspace' => $this->workspaceName])];
    }
}
