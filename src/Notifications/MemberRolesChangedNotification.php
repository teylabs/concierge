<?php

namespace Tey\Concierge\Notifications;

use Tey\Concierge\Support\MailIdentity;

class MemberRolesChangedNotification extends MembershipNotification
{
    /** @param  list<string>  $roles  the role labels the person now holds */
    public function __construct(string $workspaceName, public array $roles, ?MailIdentity $sender = null)
    {
        parent::__construct($workspaceName, $sender);
    }

    protected function subject(): string
    {
        return __('Your role in :workspace changed', ['workspace' => $this->workspaceName]);
    }

    protected function lines(): array
    {
        return [$this->roles === []
            ? __('You no longer hold a role in :workspace.', ['workspace' => $this->workspaceName])
            : __('Your role in :workspace is now :roles.', ['workspace' => $this->workspaceName, 'roles' => implode(', ', $this->roles)])];
    }
}
