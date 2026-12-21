<?php

namespace Tey\Concierge\Listeners;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Tey\Concierge\Concierge;
use Tey\Concierge\Contracts\Workspace;
use Tey\Concierge\Devices\SignedInDevices;
use Tey\Concierge\Enums\Mode;
use Tey\Concierge\Notifications\SecurityNoticeNotification;
use Tey\Concierge\Notifications\SetPasswordNotification;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Concierge\Support\CurrentWorkspace;

/**
 * Security mail (notifications.security, off by default so an upgrading app sends nothing new): a person hears of every change to how they
 * sign in, whoever made it. A changed password or email address is read from the user model, so every path counts (a settings page, a reset,
 * an import); a changed address is told at the old one. A first password set from a welcome link (SetPasswordNotification, sent by
 * concierge:owners or the app) is not a change, so it sends nothing while that link is live. Two-factor turned on (when confirmed, if Fortify asks for confirmation) or off and new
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
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->notification instanceof SetPasswordNotification && $event->notifiable instanceof Model) {
                $broker = (string) config('auth.defaults.passwords');
                Cache::put(self::firstPasswordKey($event->notifiable), true, now()->addMinutes((int) config('auth.passwords.'.$broker.'.expire', 60)));
            }
        });
    }

    public static function updated(Model $user): void
    {
        if ($user->wasChanged('password') && ! Cache::pull(self::firstPasswordKey($user), false)) {
            self::send($user, 'password_changed');
        }
        $old = $user->getOriginal('email');
        if ($user->wasChanged('email') && is_string($old) && $old !== '') {
            Notification::route('mail', $old)->notify(self::notice('email_changed', $user, (string) $user->getAttribute('email')));
        }
    }

    /** Sends a notice of `$kind` (a SecurityNoticeNotification::KINDS key) to the user, when security mail is on. */
    public static function send(mixed $user, string $kind): void
    {
        if (self::enabled() && $user instanceof Model && method_exists($user, 'notify')) {
            $user->notify(self::notice($kind, $user));
        }
    }

    private static function firstPasswordKey(Model $user): string
    {
        return 'concierge.first_password.'.$user->getMorphClass().'.'.$user->getKey();
    }

    /** When and from where: now, and this request's browser and network (neither from the command line or a queued job). */
    private static function notice(string $kind, ?Model $user, ?string $newEmail = null): SecurityNoticeNotification
    {
        $request = request();
        [$browser, $platform] = SignedInDevices::agentParts($request->userAgent());
        $device = $browser === null && $platform === null ? null : ($browser ?? 'Browser').($platform === null ? '' : ' on '.$platform);

        return new SecurityNoticeNotification($kind, CarbonImmutable::now(), $device, SignedInDevices::ipPrefix($request->ip()), $newEmail, self::timezone($user));
    }

    /** The person's own time zone (a valid `timezone` attribute), else their current workspace's (the one in context or the session's, through Concierge::mailSenderUsing()), else null for app.timezone. */
    private static function timezone(?Model $user): ?string
    {
        // Read only when the model has it (a column, an accessor or a cast), so strict models without one don't throw.
        $own = $user !== null && (array_key_exists('timezone', $user->getAttributes()) || $user->hasGetMutator('timezone') || $user->hasAttributeMutator('timezone'))
            ? $user->getAttribute('timezone') : null;
        if (is_string($own) && $own !== '') {
            try {
                return (new DateTimeZone($own))->getName();
            } catch (Exception) {
                // Not a zone PHP knows: fall back.
            }
        }
        $concierge = app(Concierge::class);
        // The workspace in context, else the one the session last worked in (account pages run outside any workspace route).
        $workspace = $concierge->context()->current();
        if ($workspace === null && Mode::configured() === Mode::Workspaces && app()->bound('session.store')) {
            $id = app(CurrentWorkspace::class)->id();
            $found = $id === null ? null : ConciergeModels::workspace()::query()->find($id);
            $workspace = $found instanceof Workspace ? $found : null;
        }

        return $workspace === null ? null : $concierge->mailSender($workspace)?->timezone;
    }
}
