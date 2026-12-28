<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tey\Concierge\Actions\SuspendMembership;
use Tey\Concierge\Concierge;
use Tey\Concierge\Http\Middleware\RequireTwoFactor;
use Tey\Concierge\Support\CurrentWorkspace;
use Tey\Concierge\Tenancy\Rls;
use Tey\Concierge\Tests\TestCase;

beforeEach(function () {
    $this->owner = host_user('owner');
    $this->acme = host_workspace('Acme', $this->owner);
    $this->globex = host_workspace('Globex', host_user('globex-owner'));
    $this->alice = host_user('alice');
    join_as($this->acme, $this->owner, $this->alice, ['admin']);
    $this->globexMembership = join_as($this->globex, $this->globex->owner()->user, $this->alice);
    $this->concierge = app(Concierge::class);

    Route::middleware(['web', 'auth', 'concierge.workspace'])->get('/_current', fn () => app(Concierge::class)->context()->current()->name);
    Route::middleware(['web', 'auth', 'concierge.fresh'])->get('/_sensitive', fn () => 'ok');
    Route::middleware(['web', 'auth', 'concierge.two-factor'])->group(function () {
        Route::match(['get', 'post'], '/_home', fn () => 'home');
        Route::get('/security', fn () => 'security')->name('security');
        Route::post('/security/two-factor', fn () => 'enrolled');
    });
});

it('switches the session to a workspace the user is an active member of, and the workspace routes follow it', function () {
    $this->actingAs($this->alice)->get('/_current')->assertOk()->assertSee('Acme');

    $this->concierge->switchTo($this->alice, $this->globex);

    expect(app(CurrentWorkspace::class)->id())->toBe($this->globex->id);
    $this->get('/_current')->assertOk()->assertSee('Globex');
});

it('refuses to switch to a workspace the user is not an active member of', function () {
    $stranger = host_workspace('Initech', host_user('initech-owner'));

    expect(fn () => $this->concierge->switchTo($this->alice, $stranger))->toThrow(AuthorizationException::class);

    SuspendMembership::run($this->globex->owner()->user, $this->globexMembership);

    expect(fn () => $this->concierge->switchTo($this->alice, $this->globex))->toThrow(AuthorizationException::class)
        ->and(session(CurrentWorkspace::SESSION_KEY))->toBeNull();
});

it('lists the user\'s workspaces through the membership source', function () {
    $workspaces = $this->concierge->workspacesOf($this->alice);

    expect(collect($workspaces)->map(fn ($member) => $member->workspace->name)->all())->toBe(['Acme', 'Globex'])
        ->and(collect($workspaces)->pluck('guest')->all())->toBe([false, false]);
});

it('sends a user who has not confirmed recently to confirm, and back', function () {
    Route::get('/confirm', fn () => 'confirm')->name('password.confirm');

    $this->actingAs($this->alice)->get('/_sensitive')->assertRedirect('/confirm');
    expect(session('url.intended'))->toEndWith('/_sensitive');

    $this->getJson('/_sensitive')->assertStatus(423);
    $this->withSession(['auth.password_confirmed_at' => time()])->get('/_sensitive')->assertOk();
});

it('counts a two-factor confirmation recorded for this user as fresh, until the timeout passes', function () {
    Route::get('/confirm', fn () => 'confirm')->name('password.confirm');
    config()->set('concierge.recent_authentication_seconds', 600);
    $this->actingAs($this->alice);

    $this->concierge->confirmedTwoFactor($this->owner);
    $this->get('/_sensitive')->assertRedirect('/confirm');

    $this->concierge->confirmedTwoFactor($this->alice);
    $this->get('/_sensitive')->assertOk();

    $this->travel(11)->minutes();
    $this->get('/_sensitive')->assertRedirect('/confirm');
});

it('fails closed when the fresh check has no route to send the user to', function () {
    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($this->alice)->get('/_sensitive'))->toThrow(RuntimeException::class, 'concierge.fresh_check_route');
});

it('lets everyone through while two-factor is not required', function () {
    $this->actingAs($this->alice)->get('/_home')->assertOk();
});

it('sends a user without two-factor to set it up, and lets setup itself through', function () {
    config()->set('concierge.two_factor', ['required' => true, 'setup_route' => 'security', 'allow' => []]);
    $this->actingAs($this->alice);

    $this->get('/_home')->assertRedirect('/security')->assertSessionHas(RequireTwoFactor::REASON, true);
    $this->post('/_home')->assertRedirect('/security')->assertSessionHas(RequireTwoFactor::REASON, true);
    $this->getJson('/_home')->assertForbidden();
    $this->get('/security')->assertOk();
    $this->post('/security/two-factor')->assertOk();

    $this->alice->forceFill(['two_factor_secret' => 'secret', 'two_factor_confirmed_at' => now()])->save();
    $this->get('/_home')->assertOk();
});

it('keeps the page it turned away for setup to return to', function () {
    config()->set('concierge.two_factor', ['required' => true, 'setup_route' => 'security', 'allow' => []]);

    $this->actingAs($this->alice)->get('/_home?tab=invitations')->assertRedirect('/security');

    expect(session('url.intended'))->toBe(url('/_home?tab=invitations'));
});

it('lets only the root itself through when the setup page is the root', function () {
    Route::middleware(['web', 'auth', 'concierge.two-factor'])->get('/', fn () => 'root')->name('root');
    config()->set('concierge.two_factor', ['required' => true, 'setup_route' => 'root', 'allow' => []]);
    $this->actingAs($this->alice);

    $this->get('/')->assertOk();
    $this->get('/_home')->assertRedirect('/');
});

it('fails closed on a two-factor setting it cannot honour', function (array $setting, string $message) {
    $this->withoutExceptionHandling();
    config()->set('concierge.two_factor', $setting);

    expect(fn () => $this->actingAs($this->alice)->get('/_home'))->toThrow(Exception::class, $message);
})->with([
    'not a bool' => [['required' => 'yes', 'setup_route' => 'security'], 'must be true or false'],
    'no setup route' => [['required' => true, 'setup_route' => 'missing'], 'setup_route'],
]);

it('passes the RLS readiness check while RLS is off, unless it is required', function () {
    $this->artisan('concierge:rls:check', ['--json' => true])->expectsOutputToContain('"outcome": "skipped"')->assertSuccessful();
    $this->artisan('concierge:rls:check', ['--require' => true, '--json' => true])->expectsOutputToContain('"outcome": "off"')->assertFailed();
});

it('fails the RLS readiness check when RLS is on but the runtime connection is not PostgreSQL', function () {
    if (config('database.connections.'.config('database.default').'.driver') === 'pgsql') {
        $this->markTestSkipped('Needs a non-PostgreSQL default connection.');
    }
    config()->set('concierge.tenancy.rls.enabled', true);

    $this->artisan('concierge:rls:check')->expectsOutputToContain('not PostgreSQL')->assertFailed();
});

it('leaves protect() and unprotect() alone when the migration runs on another driver, never opening the admin connection', function () {
    if (TestCase::usesPostgres()) {
        $this->markTestSkipped('Needs a non-PostgreSQL default connection, as an app\'s SQLite tests have.');
    }
    config()->set('concierge.tenancy.rls.enabled', true);
    config()->set('concierge.tenancy.rls.admin_connection', 'owner');
    config()->set('database.connections.owner', ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'unreachable', 'username' => 'nobody', 'password' => '']);

    Rls::protect('documents');
    Rls::unprotect('documents');

    expect(array_keys(DB::getConnections()))->not->toContain('owner');
});
