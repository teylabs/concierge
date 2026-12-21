<?php

namespace Tey\Concierge\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Tey\Concierge\Concierge;

/**
 * A change to how a person signs in (notifications.security), sent by SendSecurityMail: what changed, when, and from where (the browser and
 * system, and the IP's /24 or /48). The `security` category is locked: whatever channels the app's preferences pick, mail is always one, so
 * the notice can't be turned off per person. A changed email address is told at the old address. The time is shown in `$timezone` (chosen by
 * SendSecurityMail: the person's, else their current workspace's, else app.timezone), always with its zone.
 */
class SecurityNoticeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** The kinds of change, each with its subject. The keys are the kit's SecurityNotice types, so an app moving from it keeps them. */
    public const KINDS = [
        'password_changed' => 'Your password was changed',
        'email_changed' => 'Your email address was changed',
        'two_factor_confirmed' => 'Two-factor authentication was turned on',
        // v0.19.0's name for two_factor_confirmed, still accepted.
        'two_factor_enabled' => 'Two-factor authentication was turned on',
        'two_factor_disabled' => 'Two-factor authentication was turned off',
        'recovery_codes_regenerated' => 'New two-factor recovery codes were made',
        'passkey_added' => 'A passkey was added to your account',
        'passkey_removed' => 'A passkey was removed from your account',
        'device_signed_out' => 'A device was signed out of your account',
        'other_devices_signed_out' => 'Your other devices were signed out',
    ];

    public function __construct(
        public string $kind,
        public CarbonImmutable $at,
        public ?string $device = null,
        public ?string $ipPrefix = null,
        public ?string $newEmail = null,
        public ?string $timezone = null,
    ) {
        $this->afterCommit();
    }

    public function notificationCategory(): string
    {
        return 'security';
    }

    /** Locked: never turned off per person. */
    public function locked(): bool
    {
        return true;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return array_values(array_unique(['mail', ...app(Concierge::class)->notificationChannels($notifiable, $this)]));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject(__(self::KINDS[$this->kind]));
        foreach ($this->lines() as $line) {
            $mail->line($line);
        }

        return $mail->line(__('If this wasn\'t you, change your password now and contact us.'));
    }

    /** @return array{category: string, kind: string, subject: string, lines: list<string>} */
    public function toArray(object $notifiable): array
    {
        return ['category' => 'security', 'kind' => $this->kind, 'subject' => __(self::KINDS[$this->kind]), 'lines' => $this->lines()];
    }

    /** @return list<string> */
    private function lines(): array
    {
        $at = $this->at->setTimezone($this->timezone ?? (string) config('app.timezone', 'UTC'));
        $lines = [__(self::KINDS[$this->kind]).'.', __('When: :date.', ['date' => $at->format('D, M j, Y g:i A T')])];
        if ($this->newEmail !== null) {
            $lines[] = __('The new address is :email.', ['email' => $this->newEmail]);
        }
        if ($this->device !== null || $this->ipPrefix !== null) {
            $lines[] = __('From :device, network :network.', ['device' => $this->device ?? __('an unknown device'), 'network' => $this->ipPrefix ?? __('unknown')]);
        }

        return $lines;
    }
}
