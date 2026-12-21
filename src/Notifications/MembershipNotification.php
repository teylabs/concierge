<?php

namespace Tey\Concierge\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Tey\Concierge\Concierge;
use Tey\Concierge\Support\MailIdentity;

/**
 * A mail about a person's place in a workspace (notifications.membership), sent by SendMembershipMail on Concierge's own events. Queued, and
 * built from what the event knew, so it reads no workspace row when it runs. Sent as the workspace (Concierge::mailSenderUsing()), on the
 * channels Concierge::notificationChannelsUsing() picks (mail by default); notificationCategory() names its group in a notification centre.
 */
abstract class MembershipNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** The workspace's key, for a mail layout that prints that workspace's details (`$workspaceId`), such as its mailing address. */
    public int|string|null $workspaceId = null;

    public function __construct(
        public string $workspaceName,
        public ?MailIdentity $sender = null,
    ) {
        $this->afterCommit();
    }

    /** The group a notification centre files it under: `membership` (role, removal, suspension, ownership) or `people` (someone joined). */
    public function notificationCategory(): string
    {
        return 'membership';
    }

    abstract protected function subject(): string;

    /** @return list<string> */
    abstract protected function lines(): array;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return app(Concierge::class)->notificationChannels($notifiable, $this);
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The workspace's name and key, for a mail layout's header and footer (`$workspaceName`, `$workspaceId`), which otherwise show the app's.
        $mail = (new MailMessage)->markdown('notifications::email', ['workspaceName' => $this->workspaceName, 'workspaceId' => $this->workspaceId])->subject($this->subject());
        foreach ($this->lines() as $line) {
            $mail->line($line);
        }
        if ($this->sender?->fromAddress !== null || $this->sender?->fromName !== null) {
            $mail->from($this->sender->fromAddress ?? (string) config('mail.from.address'), $this->sender->fromName ?? config('mail.from.name'));
        }
        if ($this->sender?->replyTo !== null) {
            $mail->replyTo($this->sender->replyTo);
        }
        if ($this->sender?->salutation !== null) {
            $mail->salutation($this->sender->salutation);
        }

        return $mail;
    }

    /** @return array{category: string, workspace: string, workspaceId: int|string|null, subject: string, lines: list<string>} */
    public function toArray(object $notifiable): array
    {
        return ['category' => $this->notificationCategory(), 'workspace' => $this->workspaceName, 'workspaceId' => $this->workspaceId, 'subject' => $this->subject(), 'lines' => $this->lines()];
    }
}
