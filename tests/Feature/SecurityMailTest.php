<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;
use Tey\Concierge\Concierge;
use Tey\Concierge\Listeners\SendSecurityMail;
use Tey\Concierge\Notifications\SecurityNoticeNotification;
use Tey\Concierge\Notifications\SetPasswordNotification;
use Tey\Concierge\Support\MailIdentity;

const SECURITY_MAC_CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

beforeEach(function () {
    $this->alice = host_user('alice');
    config()->set('concierge.notifications.security', true);
    SendSecurityMail::register();
    Notification::fake();
});

function security_kinds(object $notifiable): array
{
    return Notification::sent($notifiable, SecurityNoticeNotification::class)->map(fn (SecurityNoticeNotification $n) => $n->kind)->values()->all();
}

it('tells a person their password changed, with when and from where, however it changed', function () {
    Route::post('/change-password', function () {
        test()->alice->forceFill(['password' => 'new-secret'])->save();

        return 'ok';
    });

    $this->withHeaders(['User-Agent' => SECURITY_MAC_CHROME])->post('/change-password')->assertOk();

    Notification::assertSentTo($this->alice, SecurityNoticeNotification::class, function (SecurityNoticeNotification $n) {
        $mail = $n->toMail($this->alice);

        return $n->kind === 'password_changed' && $n->device === 'Chrome on macOS' && $n->ipPrefix === '127.0.0.0/24'
            && $mail->subject === 'Your password was changed' && $mail->introLines[0] === 'Your password was changed.' && str_contains($mail->introLines[1], 'When: ') && $mail->introLines[2] === 'From Chrome on macOS, network 127.0.0.0/24.'
            && $n->notificationCategory() === 'security' && $n->locked();
    });

});

it('tells the old address when the email address changes, and nothing for other changes', function () {
    $this->alice->forceFill(['name' => 'Alice B.'])->save();
    $this->alice->forceFill(['email' => 'alice.b@example.test'])->save();

    Notification::assertSentOnDemand(SecurityNoticeNotification::class, function (SecurityNoticeNotification $n, array $channels, AnonymousNotifiable $notifiable) {
        return $notifiable->routes['mail'] === 'alice@example.test' && $n->kind === 'email_changed' && $n->newEmail === 'alice.b@example.test'
            && in_array('The new address is alice.b@example.test.', $n->toMail($notifiable)->introLines, true);
    });
    expect(security_kinds($this->alice))->toBe([]);
});

it('tells a person of two-factor, recovery code and passkey changes', function () {
    event(new TwoFactorAuthenticationEnabled($this->alice));
    event(new RecoveryCodesGenerated($this->alice));
    event(new TwoFactorAuthenticationDisabled($this->alice));
    event(new PasskeyRegistered($this->alice, new Passkey));
    event(new PasskeyDeleted($this->alice, new Passkey));

    expect(security_kinds($this->alice))->toBe(['two_factor_confirmed', 'recovery_codes_regenerated', 'two_factor_disabled', 'passkey_added', 'passkey_removed']);
});

it('always mails, whatever channels the app picks, and sends nothing while notifications.security is off', function () {
    app(Concierge::class)->notificationChannelsUsing(fn () => ['database']);
    expect((new SecurityNoticeNotification('password_changed', now()->toImmutable()))->via($this->alice))->toBe(['mail', 'database']);

    config()->set('concierge.notifications.security', false);
    $this->alice->forceFill(['password' => 'new-secret'])->save();
    SendSecurityMail::send($this->alice, 'password_changed');

    Notification::assertNothingSent();
});

it('still accepts v0.19.0\'s two_factor_enabled kind', function () {
    SendSecurityMail::send($this->alice, 'two_factor_enabled');

    Notification::assertSentTo($this->alice, SecurityNoticeNotification::class, fn (SecurityNoticeNotification $n) => $n->toMail($this->alice)->subject === 'Two-factor authentication was turned on');
});

it('sends nothing for a first password set from a welcome link, and tells of the next change', function () {
    event(new NotificationSent($this->alice, new SetPasswordNotification('token', 'Acme'), 'mail'));

    $this->alice->forceFill(['password' => 'first-secret'])->save();
    expect(security_kinds($this->alice))->toBe([]);

    $this->alice->forceFill(['password' => 'second-secret'])->save();
    expect(security_kinds($this->alice))->toBe(['password_changed']);
});

it('tells of a change once the welcome link has lapsed unused', function () {
    event(new NotificationSent($this->alice, new SetPasswordNotification('token', 'Acme'), 'mail'));
    $this->travel((int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60) + 1)->minutes();

    $this->alice->forceFill(['password' => 'new-secret'])->save();
    expect(security_kinds($this->alice))->toBe(['password_changed']);
});

it('shows the time once, in the person\'s own time zone when they have one, else their workspace\'s, else the app\'s', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 14:00:00', 'UTC'));
    $owner = host_user('owner');
    $acme = host_workspace('Acme', $owner);
    join_as($acme, $owner, $this->alice);
    app(Concierge::class)->mailSenderUsing(fn ($workspace) => new MailIdentity(timezone: 'America/Toronto'));
    $when = fn () => Notification::sent($this->alice, SecurityNoticeNotification::class)->last()->toMail($this->alice)->introLines;

    SendSecurityMail::send($this->alice, 'two_factor_confirmed');
    expect(array_slice($when(), 0, 2))->toBe(['Two-factor authentication was turned on.', 'When: Mon, Dec 21, 2026 2:00 PM UTC.']);

    $this->actingAs($this->alice);
    app(Concierge::class)->switchTo($this->alice, $acme);
    SendSecurityMail::send($this->alice, 'two_factor_confirmed');
    expect($when()[1])->toBe('When: Mon, Dec 21, 2026 9:00 AM EST.');

    $this->alice->setAttribute('timezone', 'America/Regina');
    SendSecurityMail::send($this->alice, 'two_factor_confirmed');
    expect($when()[1])->toBe('When: Mon, Dec 21, 2026 8:00 AM CST.');

    // An alias PHP accepts but timezone_identifiers_list() leaves out, against a workspace in another zone.
    app(Concierge::class)->mailSenderUsing(fn ($workspace) => new MailIdentity(timezone: 'America/Halifax'));
    $this->alice->setAttribute('timezone', 'America/Montreal');
    SendSecurityMail::send($this->alice, 'two_factor_confirmed');
    expect($when()[1])->toBe('When: Mon, Dec 21, 2026 9:00 AM EST.');

    $this->alice->setAttribute('timezone', 'Not/AZone');
    SendSecurityMail::send($this->alice, 'two_factor_confirmed');
    expect($when()[1])->toBe('When: Mon, Dec 21, 2026 10:00 AM AST.');
});

it('falls back past a user model with no timezone attribute, even with strict models', function () {
    Model::preventAccessingMissingAttributes();
    try {
        $alice = $this->alice->fresh();
        $alice->forceFill(['password' => 'new-secret'])->save();

        expect(security_kinds($alice))->toBe(['password_changed']);
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }
});
