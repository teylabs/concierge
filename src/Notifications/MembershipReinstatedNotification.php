<?php

namespace Tey\Concierge\Notifications;

class MembershipReinstatedNotification extends MembershipNotification
{
    protected function subject(): string
    {
        return __('Your access to :workspace is back', ['workspace' => $this->workspaceName]);
    }

    protected function lines(): array
    {
        return [__('You can use :workspace again.', ['workspace' => $this->workspaceName])];
    }
}
