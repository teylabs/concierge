<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tey\Concierge\Actions\TransferOwnership;
use Tey\Concierge\Concierge;
use Tey\Concierge\Events\MembershipRemoved;
use Tey\Concierge\Models\Membership;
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
    $globex = host_workspace('Globex', host_user('globex-owner'));
    join_as($globex, $globex->owner()->user, $this->alice);

    app(Concierge::class)->assertCanDeleteAccount($this->alice);
    $this->alice->delete();

    expect(User::query()->find($this->alice->id))->toBeNull()
        ->and(Membership::query()->where('user_id', $this->alice->id)->exists())->toBeFalse()
        ->and(Membership::query()->whereKey($this->owner->membershipIn($this->acme)->id)->exists())->toBeTrue();
    Event::assertDispatchedTimes(MembershipRemoved::class, 2);
});
