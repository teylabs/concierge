<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Tey\Concierge\Actions\AllowSupportAccess;
use Tey\Concierge\Actions\RevokeSupportAccess;
use Tey\Concierge\Concierge;
use Tey\Concierge\Contracts\RecentAuthentication;
use Tey\Concierge\Enums\AccountStatus;
use Tey\Concierge\Events\SupportSessionEnded;
use Tey\Concierge\Events\SupportSessionStarted;
use Tey\Concierge\Models\Invitation;
use Tey\Concierge\Models\SupportSession;

function support_denied(string $code): Closure
{
    return fn (AuthorizationException $e) => expect($e->getCode())->toBe($code);
}

beforeEach(function () {
    $this->owner = host_user('owner');
    $this->workspace = host_workspace('Acme', $this->owner);
    $this->admin = host_user('admin');
    $this->adminMembership = join_as($this->workspace, $this->owner, $this->admin, ['admin']);
    $this->support = host_user('platform');
    confirm_recent_authentication();
});

it('lets only the owner allow support access, for a clamped time, one grant at a time', function () {
    expect(fn () => AllowSupportAccess::run($this->admin, $this->workspace))->toThrow(support_denied('not_owner'));

    $first = AllowSupportAccess::run($this->owner, $this->workspace, 9999);
    expect($first->expires_at->diffInMinutes(now(), true))->toBeGreaterThan(239)->toBeLessThan(241);

    $second = AllowSupportAccess::run($this->owner, $this->workspace, 30);
    expect($first->fresh()->revoked_at)->not->toBeNull()
        ->and($second->isOpen())->toBeTrue()
        ->and($second->user_id)->toBe($this->owner->id);
});

it('signs support in as the owner who allowed it, records it, and signs them back in as themselves', function () {
    Event::fake([SupportSessionStarted::class, SupportSessionEnded::class]);
    $grant = AllowSupportAccess::run($this->owner, $this->workspace);

    $this->actingAs($this->support)->post('/support/'.$grant->id)->assertOk();
    $this->get('/whoami')->assertSee('owner@example.test');

    $session = SupportSession::query()->sole();
    expect([$session->operator_id, $session->user_id, $session->workspace_id])->toBe([$this->support->id, $this->owner->id, $this->workspace->id]);
    Event::assertDispatched(SupportSessionStarted::class, fn ($e) => $e->operatorId === $this->support->id && $e->userId === $this->owner->id);

    $this->post('/support-end')->assertOk();
    $this->get('/whoami')->assertSee('platform@example.test');
    expect($session->fresh()->end_reason)->toBe('ended');
    Event::assertDispatched(SupportSessionEnded::class, fn ($e) => $e->reason === 'ended');
});

it('refuses anyone the support ability does not allow, and access that has ended', function () {
    $grant = AllowSupportAccess::run($this->owner, $this->workspace);
    $this->actingAs($this->admin)->post('/support/'.$grant->id)->assertForbidden();

    RevokeSupportAccess::run($this->owner, $grant);
    $this->actingAs($this->support)->post('/support/'.$grant->id)->assertForbidden();
    expect(SupportSession::query()->count())->toBe(0);
});

it('refuses starting as yourself, as a deactivated account, or from inside another session', function () {
    // The owner can also be a platform owner; they still can't support themselves.
    config()->set('concierge.tenant_invitations.platform_owners', ['platform@example.test', 'owner@example.test']);
    $grant = AllowSupportAccess::run($this->owner, $this->workspace);
    $this->actingAs($this->owner)->post('/support/'.$grant->id)->assertForbidden();

    app(Concierge::class)->account($this->owner)->forceFill(['status' => AccountStatus::Deactivated])->save();
    $this->actingAs($this->support)->post('/support/'.$grant->id)->assertForbidden();
    expect(SupportSession::query()->count())->toBe(0);

    app(Concierge::class)->account($this->owner)->forceFill(['status' => AccountStatus::Active])->save();
    $other = host_user('other');
    $otherGrant = AllowSupportAccess::run($other, host_workspace('Beta', $other));
    $this->actingAs($this->support)->post('/support/'.$grant->id)->assertOk();
    // Now signed in as the owner, who the ability also allows: only the open session refuses this.
    $this->post('/support/'.$otherGrant->id)->assertForbidden();
    expect(SupportSession::query()->count())->toBe(1);
});

it('ends the session when the access expires or the owner revokes it, sending support back as themselves', function () {
    $grant = AllowSupportAccess::run($this->owner, $this->workspace, 10);
    $this->actingAs($this->support)->post('/support/'.$grant->id)->assertOk();

    $this->travel(11)->minutes();
    $this->get('/whoami')->assertRedirect('/support-ended');
    $this->get('/whoami')->assertSee('platform@example.test');
    expect(SupportSession::query()->sole()->end_reason)->toBe('expired');

    $this->travelBack();
    $again = AllowSupportAccess::run($this->owner, $this->workspace);
    $this->post('/support/'.$again->id)->assertOk();
    RevokeSupportAccess::run($this->owner, $again);
    $this->get('/whoami')->assertRedirect('/support-ended');
    expect(SupportSession::query()->latest('id')->first()->end_reason)->toBe('revoked');
});

it('refuses unsupported routes and anything that needs recent authentication during a session', function () {
    $grant = AllowSupportAccess::run($this->owner, $this->workspace);
    $this->actingAs($this->support)->put('/password')->assertOk();
    $this->post('/support/'.$grant->id)->assertOk();

    $this->put('/password')->assertForbidden();
    // Even with the password just confirmed, a support session is never recently authenticated, whatever the host binds.
    app()->forgetInstance(RecentAuthentication::class);
    $this->post('/transfer/'.$this->adminMembership->id)->assertForbidden();
    expect(app(Concierge::class)->ownerOf($this->workspace)->user_id)->toBe($this->owner->id);

    // Outside one, the same request transfers.
    $this->post('/support-end')->assertOk();
    $this->actingAs($this->owner)->post('/transfer/'.$this->adminMembership->id)->assertOk();
});

it('leaves the support person\'s own password confirmation behind', function () {
    $grant = AllowSupportAccess::run($this->owner, $this->workspace);
    $this->actingAs($this->support)->withSession(['auth.password_confirmed_at' => time()]);
    $this->get('/two-factor')->assertOk();

    $this->post('/support/'.$grant->id)->assertOk();
    $this->get('/two-factor')->assertRedirect('/confirm-password');
});

it('records signing out as the end of the session, without signing support back in', function () {
    Event::fake([SupportSessionEnded::class]);
    $grant = AllowSupportAccess::run($this->owner, $this->workspace);
    $this->actingAs($this->support)->post('/support/'.$grant->id)->assertOk();

    $this->post('/logout')->assertOk();
    expect(SupportSession::query()->sole()->end_reason)->toBe('signed_out');
    Event::assertDispatched(SupportSessionEnded::class, fn ($e) => $e->reason === 'signed_out');

    $this->get('/whoami')->assertOk()->assertDontSee('@example.test');
});

it('keeps the record of a session after the support person\'s account is deleted', function () {
    $grant = AllowSupportAccess::run($this->owner, $this->workspace);
    $this->actingAs($this->support)->post('/support/'.$grant->id)->assertOk();
    $this->post('/support-end')->assertOk();

    $this->support->delete();
    expect(SupportSession::query()->sole())->operator_id->toBeNull()->user_id->toBe($this->owner->id)->end_reason->toBe('ended');
});

it('refuses support inviting its own email during a session, so no access outlives the grant', function () {
    $invitations = Invitation::query()->count();
    $grant = AllowSupportAccess::run($this->owner, $this->workspace);
    $this->actingAs($this->support)->post('/support/'.$grant->id)->assertOk();

    // Signed in as the owner, support invites itself as admin: refused, and nothing is left to accept later.
    $this->post('/invite/'.$this->workspace->id, ['email' => 'platform@example.test'])->assertForbidden();
    $this->post('/invite/'.$this->workspace->id, ['email' => 'platform+alias@example.test'])->assertForbidden();
    expect(Invitation::query()->count())->toBe($invitations);

    // The owner, signed in as themselves, still invites.
    $this->post('/support-end')->assertOk();
    $this->actingAs($this->owner)->post('/invite/'.$this->workspace->id, ['email' => 'new@example.test'])->assertOk();
    expect(Invitation::query()->count())->toBe($invitations + 1);
});

it('guards every action that changes who has access, or to what', function () {
    // Reads, role sync, and support's own start, end, allow and revoke decide for themselves.
    $exempt = ['InspectInvitation', 'InspectTenantInvitation', 'SyncRoleDefinitions', 'AllowSupportAccess', 'RevokeSupportAccess', 'StartSupportSession', 'EndSupportSession'];
    $unguarded = collect(glob(dirname(__DIR__, 2).'/src/Actions/*.php'))
        ->reject(fn (string $file) => in_array(basename($file, '.php'), $exempt, true))
        ->reject(fn (string $file) => str_contains((string) file_get_contents($file), 'SupportSessions::refuseAccessChanges()'))
        ->map(fn (string $file) => basename($file, '.php'))->values()->all();

    expect($unguarded)->toBe([], 'Call SupportSessions::refuseAccessChanges() first in: '.implode(', ', $unguarded));
});
