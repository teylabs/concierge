<?php

namespace Tey\Concierge\Notifications;

use Tey\Concierge\Support\MailIdentity;

/** Sent to both sides of a transfer: the new owner ($toRecipient) and the previous one. */
class OwnershipTransferredNotification extends MembershipNotification
{
    public function __construct(string $workspaceName, public string $newOwnerName, public bool $toRecipient, ?MailIdentity $sender = null)
    {
        parent::__construct($workspaceName, $sender);
    }

    protected function subject(): string
    {
        return $this->toRecipient
            ? __('You now own :workspace', ['workspace' => $this->workspaceName])
            : __('Ownership of :workspace moved to :name', ['workspace' => $this->workspaceName, 'name' => $this->newOwnerName]);
    }

    protected function lines(): array
    {
        return [$this->toRecipient
            ? __('You are now the owner of :workspace.', ['workspace' => $this->workspaceName])
            : __(':name is now the owner of :workspace.', ['workspace' => $this->workspaceName, 'name' => $this->newOwnerName])];
    }
}
