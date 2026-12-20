<?php

namespace Tey\Concierge\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Tey\Concierge\Devices\SignedInDevices;
use Tey\Concierge\Notifications\SecurityNoticeNotification;

/**
 * Security mail (notifications.security, off by default so an upgrading app sends nothing new): a person hears of every change to how they
 * sign in, whoever made it. A changed password or email address is read from the user model, so every path counts (a settings page, a reset,
 * an import); a changed address is told at the old one. Two-factor turned on (when confirmed, if Fortify asks for confirmation) or off and new
 * recovery codes come from Fortify's events, passkeys from laravel/passkeys', and signed-out devices from Concierge::signOutDevice() and
 * signOutOtherDevices().
 */
final class SendSecurityMail
{
    public static function enabled(): bool
    {
        return (bool) config('concierge.notifications.security', false);
    }

    public static function register(): void
    {
        if (! self::enabled()) {
            return;
        }
        $user = config('concierge.models.user');
        if (is_string($user)) {
            Event::listen('eloquent.updated: '.$user, fn (Model $user) => self::updated($user));
        }
        $confirms = class_exists(Features::class) && Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        $events = [
            $confirms ? 'Laravel\\Fortify\\Events\\TwoFactorAuthenticationConfirmed' : 'Laravel\\Fortify\\Events\\TwoFactorAuthenticationEnabled' => 'two_factor_confirmed',
            'Laravel\\Fortify\\Events\\TwoFactorAuthenticationDisabled' => 'two_factor_disabled',
            'Laravel\\Fortify\\Events\\RecoveryCodesGenerated' => 'recovery_codes_regenerated',
            'Laravel\\Passkeys\\Events\\PasskeyRegistered' => 'passkey_added',
            'Laravel\\Passkeys\\Events\\PasskeyDeleted' => 'passkey_removed',
        ];
        foreach ($events as $event => $kind) {
            Event::listen($event, fn (object $event) => self::send($event->user, $kind));
        }
    }

    public static function updated(Model $user): void
    {
        if ($user->wasChanged('password')) {
            self::send($user, 'password_changed');
        }
        $old = $user->getOriginal('email');
        if ($user->wasChanged('email') && is_string($old) && $old !== '') {
            Notification::route('mail', $old)->notify(self::notice('email_changed', (string) $user->getAttribute('email')));
        }
    }

    /** Sends a notice of `$kind` (a SecurityNoticeNotification::KINDS key) to the user, when security mail is on. */
    public static function send(mixed $user, string $kind): void
    {
        if (self::enabled() && $user instanceof Model && method_exists($user, 'notify')) {
            $user->notify(self::notice($kind));
        }
    }

    /** When and from where: now, and this request's browser and network (neither from the command line or a queued job). */
    private static function notice(string $kind, ?string $newEmail = null): SecurityNoticeNotification
    {
        $request = request();
        [$browser, $platform] = SignedInDevices::agentParts($request->userAgent());
        $device = $browser === null && $platform === null ? null : ($browser ?? 'Browser').($platform === null ? '' : ' on '.$platform);

        return new SecurityNoticeNotification($kind, CarbonImmutable::now(), $device, SignedInDevices::ipPrefix($request->ip()), $newEmail);
    }
}
