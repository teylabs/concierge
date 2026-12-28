<?php

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Activitylog\Models\Activity;
use Tey\Concierge\Listeners\RecordActivity;
use Tey\Concierge\Tenancy\Rls;
use Tey\Concierge\Tests\TestCase;
use Workbench\App\Models\User;

beforeEach(function () {
    (require __DIR__.'/../../vendor/spatie/laravel-activitylog/database/migrations/create_activity_log_table.php.stub')->up();
    if (TestCase::usesPostgres()) {
        Rls::stamp('activity_log', [null, (new User)->getMorphClass()], 'subject_type');
    }
});

it('writes Concierge\'s events to the concierge log, by their actor and inside their workspace', function () {
    $owner = host_user('owner');
    $workspace = host_workspace('Acme', $owner);
    $alice = host_user('alice');
    join_as($workspace, $owner, $alice, ['admin']);

    $activities = Activity::query()->inLog(RecordActivity::LOG)->orderBy('id')->get();
    $invited = $activities->firstWhere('description', 'member_invited');

    expect($activities->pluck('description')->all())->toBe(['workspace_established', 'member_invited', 'invitation_accepted'])
        ->and($invited->event)->toBe('member_invited')
        ->and($invited->causer_id)->toBe($owner->id)
        ->and($invited->properties['workspaceId'])->toBe($workspace->id)
        ->and($activities->firstWhere('description', 'invitation_accepted')->causer_id)->toBe($alice->id);

    if (TestCase::usesPostgres()) {
        expect(DB::table('activity_log')->orderBy('id')->pluck('workspace_id')->all())->toBe([$workspace->id, $workspace->id, $workspace->id]);
    }
});

it('writes every sign-in and sign-out with the person as its subject to an unstamped table, and none to a stamped one', function () {
    $alice = host_user('alice');

    event(new Login('web', $alice, false));
    event(new Logout('web', $alice));

    // A stamped table shows a row with no workspace to every workspace, so one workspace would see when another's members sign in.
    if (TestCase::usesPostgres()) {
        expect(DB::table('activity_log')->count())->toBe(0);

        return;
    }

    $activities = Activity::query()->inLog(RecordActivity::LOG)->orderBy('id')->get();
    expect($activities->pluck('description')->all())->toBe(['signed_in', 'signed_out'])
        ->and($activities->pluck('subject_id')->all())->toBe([$alice->id, $alice->id])
        ->and($activities->pluck('causer_id')->all())->toBe([$alice->id, $alice->id])
        ->and($activities->first()->properties['guard'])->toBe('web');
});

it('records a member deleting their own account, with no causer once they are gone', function () {
    $owner = host_user('owner');
    $workspace = host_workspace('Acme', $owner);
    $alice = host_user('alice');
    join_as($workspace, $owner, $alice, ['admin']);
    $aliceId = $alice->id;

    DB::transaction(fn () => $alice->delete());

    $left = Activity::query()->inLog(RecordActivity::LOG)->orderByDesc('id')->first();
    expect($left->causer_id)->toBeNull()
        ->and($left->properties->toArray())->toMatchArray(['workspaceId' => $workspace->id])
        ->and(collect($left->properties->toArray())->contains($aliceId))->toBeTrue();
});

it('writes nothing with concierge.audit.enabled off', function () {
    config()->set('concierge.audit.enabled', false);
    Event::forget('Tey\\Concierge\\Events\\*');
    Event::forget(Login::class);
    RecordActivity::register();

    host_workspace('Acme', host_user('owner'));
    event(new Login('web', host_user('alice'), false));

    expect(Activity::query()->count())->toBe(0);
});
