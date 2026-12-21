<?php

namespace Tey\Concierge\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Tey\Concierge\Support\MailIdentity;

class InvitationNotification extends Notification
{
    public function __construct(
        public string $workspaceName,
        public string $url,
        public CarbonInterface $expiresAt,
        public ?string $message = null,
        public ?MailIdentity $sender = null,
        /** The workspace's key (null for an app-wide invitation), for a mail layout that prints that workspace's details. */
        public int|string|null $workspaceId = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The workspace's name and key, for a mail layout's header and footer (`$workspaceName`, `$workspaceId`), which otherwise show the app's.
        $mail = (new MailMessage)->markdown('notifications::email', ['workspaceName' => $this->workspaceName, 'workspaceId' => $this->workspaceId])
            ->subject(__('You have been invited to join :workspace', ['workspace' => $this->workspaceName]))
            ->line(__('You have been invited to join :workspace.', ['workspace' => $this->workspaceName]));

        if ($this->message !== null) {
            $mail->line($this->message);
        }

        // Shown in the workspace's timezone when the sender names one, else the app's, always with its zone so it can't be misread.
        $expires = $this->expiresAt->copy()->setTimezone($this->sender->timezone ?? (string) config('app.timezone', 'UTC'));

        $mail->action(__('View invitation'), $this->url)
            ->line(__('This invitation expires :date.', ['date' => $expires->format('D, M j, Y g:i A T')]));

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
}
