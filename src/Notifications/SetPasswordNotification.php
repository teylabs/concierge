<?php

namespace Tey\Concierge\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The first mail a new owner made by concierge:owners gets: a welcome with a
 * link to set their password, not Laravel's "reset your password" copy. The
 * link is the password broker's, built as ResetPassword builds it (so an app's
 * ResetPassword::createUrlUsing() still applies), and expires with the broker.
 */
class SetPasswordNotification extends ResetPassword
{
    public function __construct(#[\SensitiveParameter] string $token, public string $workspaceName)
    {
        parent::__construct($token);
    }

    public function toMail($notifiable): MailMessage
    {
        $broker = (string) config('auth.defaults.passwords');

        return (new MailMessage)
            ->subject(__('Set your password for :workspace', ['workspace' => $this->workspaceName]))
            ->line(__('You are the owner of :workspace. Set a password to sign in.', ['workspace' => $this->workspaceName]))
            ->action(__('Set your password'), $this->resetUrl($notifiable))
            ->line(__('This link expires in :count minutes.', ['count' => config('auth.passwords.'.$broker.'.expire')]))
            ->line(__('If you were not expecting this, you can ignore this email.'));
    }
}
