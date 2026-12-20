<?php

namespace Tey\Concierge\Notifications;

class MembershipRemovedNotification extends MembershipNotification
{
    protected function subject(): string
    {
        return __('You were removed from :workspace', ['workspace' => $this->workspaceName]);
    }

    protected function lines(): array
    {
        return [__('You no longer have access to :workspace.', ['workspace' => $this->workspaceName])];
    }
}
