<?php

namespace Tey\Concierge\Notifications;

use Tey\Concierge\Support\MailIdentity;

class MembershipSuspendedNotification extends MembershipNotification
{
    public function __construct(string $workspaceName, public ?string $reason = null, ?MailIdentity $sender = null)
    {
        parent::__construct($workspaceName, $sender);
    }

    protected function subject(): string
    {
        return __('Your access to :workspace is suspended', ['workspace' => $this->workspaceName]);
    }

    protected function lines(): array
    {
        $lines = [__('Your access to :workspace is suspended until someone there reinstates it.', ['workspace' => $this->workspaceName])];
        if ($this->reason !== null && $this->reason !== '') {
            $lines[] = __('Reason: :reason', ['reason' => $this->reason]);
        }

        return $lines;
    }
}
