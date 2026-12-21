<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tey\Concierge\Actions\TransferOwnership;
use Tey\Concierge\Concierge;
use Tey\Concierge\Events\MembershipRemoved;
use Tey\Concierge\Models\Invitation;
use Tey\Concierge\Models\Membership;
use Tey\Concierge\Models\MembershipScope;
use Workbench\App\Models\User;

function owner_refused(string $message): Closure
{
    return fn (ValidationException $e) => expect($e->errors())->toBe(['password' => [$message]]);
}

beforeEach(function () {
    $this->owner = host_user('owner');
    $this->acme = host_workspace('Acme', $this->owner);
    $this->alice = host_user('alice');
    $this->aliceMembership = join_as($this->acme, $this->owner, $this->alice, ['admin']);
});

it('refuses deleting the account of a workspace owner, naming what they own, until ownership moves', function () {
    host_workspace('Globex', $this->owner);
    $concierge = app(Concierge::class);
    $both = owner_refused('This account owns Acme, Globex; transfer ownership of those workspaces or delete them before deleting the account.');

    expect(fn () => $concierge->assertCanDeleteAccount($this->owner))->toThrow($both)
        ->and(fn () => $this->owner->delete())->toThrow($both)
        ->and(User::query()->find($this->owner->id))->not->toBeNull();

    confirm_recent_authentication();
    TransferOwnership::run($this->owner, $this->aliceMembership);

    expect(fn () => $concierge->assertCanDeleteAccount($this->owner))
        ->toThrow(owner_refused('This account owns Globex; transfer ownership of that workspace or delete it before deleting the account.'))
        ->and(fn () => $concierge->assertCanDeleteAccount($this->alice))
        ->toThrow(owner_refused('This account owns Acme; transfer ownership of that workspace or delete it before deleting the account.'));
});

it('lets a member who owns nothing, and someone with no workspace, delete their account', function () {
    $concierge = app(Concierge::class);
    $loner = host_user('loner');

    $concierge->assertCanDeleteAccount($this->alice);
    $concierge->assertCanDeleteAccount($loner);
    $loner->delete();

    expect(User::query()->find($loner->id))->toBeNull();
});

it('lets a member who owns nothing delete their account: their memberships end and their rows go', function () {
    Event::fake([MembershipRemoved::class]);
    // Alice once owned Globex and handed it on, so its ownership points back at her membership there.
    $globex = host_workspace('Globex', $this->alice);
    $bob = host_user('bob');
    $bobMembership = join_as($globex, $this->alice, $bob, ['admin']);
    confirm_recent_authentication();
    TransferOwnership::run($this->alice, $bobMembership);
    $globexMembership = $this->alice->membershipIn($globex);
    MembershipScope::query()->forceCreate(['membership_id' => $this->aliceMembership->id, 'scope_type' => 'document', 'scope_id' => '1', 'active' => true]);
    $ids = [$this->aliceMembership->id, $globexMembership->id];

    expect(DB::table('workspace_ownerships')->where('workspace_id', $globex->id)->value('previous_membership_id'))->toBe($globexMembership->id)
        ->and(Invitation::query()->where('accepted_membership_id', $this->aliceMembership->id)->exists())->toBeTrue();

    app(Concierge::class)->assertCanDeleteAccount($this->alice);
    $this->alice->delete();

    expect(User::query()->find($this->alice->id))->toBeNull()
        ->and(Membership::query()->whereKey($ids)->exists())->toBeFalse()
        ->and(MembershipScope::query()->whereIn('membership_id', $ids)->exists())->toBeFalse()
        ->and(DB::table('workspace_ownerships')->where('workspace_id', $globex->id)->value('previous_membership_id'))->toBeNull()
        ->and(DB::table('workspace_ownerships')->where('workspace_id', $globex->id)->value('membership_id'))->toBe($bobMembership->id)
        ->and(Invitation::query()->whereIn('accepted_membership_id', $ids)->exists())->toBeFalse()
        ->and(Membership::query()->whereKey($this->owner->membershipIn($this->acme)->id)->exists())->toBeTrue();
    Event::assertDispatchedTimes(MembershipRemoved::class, 2);
});
