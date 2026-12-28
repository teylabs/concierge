<?php

namespace Tey\Concierge\Support;

/**
 * Who a mail Concierge sends on a workspace's behalf comes from, as the app's
 * Concierge::invitationSenderUsing() callback returns it: the sender's address
 * and name, where replies go, the sign-off, and the timezone dates are shown
 * in. Anything left null keeps the app's mail defaults (config/mail.php, and
 * app.timezone for dates).
 */
final readonly class MailIdentity
{
    public function __construct(
        public ?string $fromAddress = null,
        public ?string $fromName = null,
        public ?string $replyTo = null,
        public ?string $salutation = null,
        public ?string $timezone = null,
    ) {}
}
