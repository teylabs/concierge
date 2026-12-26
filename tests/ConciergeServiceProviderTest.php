<?php

use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use Tey\Concierge\ConciergeServiceProvider;
use Tey\Concierge\Tests\TestCase;

afterEach(function () {
    File::delete(config_path('concierge.php'));
});

it('declares the provider for laravel package discovery', function () {
    $composer = json_decode(File::get(__DIR__.'/../composer.json'), true);

    expect($composer['extra']['laravel']['providers'])->toBe([ConciergeServiceProvider::class]);
});

it('defaults invitation expiry to seven days', function () {
    expect(config('concierge.invitations.expires_after_days'))->toBe(7);
});

it('reads owner emails from the environment, trimming whitespace and dropping blanks', function () {
    $env = Env::getRepository();
    $before = $env->get('CONCIERGE_OWNERS');
    $env->clear('CONCIERGE_OWNERS');
    $env->set('CONCIERGE_OWNERS', ' first@example.test, ,Second@Example.Test,, ');

    try {
        $config = require __DIR__.'/../config/concierge.php';

        expect($config['owners'])->toBe(['first@example.test', 'Second@Example.Test']);
    } finally {
        $env->clear('CONCIERGE_OWNERS');
        if ($before !== null) {
            $env->set('CONCIERGE_OWNERS', $before);
        }
    }
});

it('reads no owners when CONCIERGE_OWNERS is not a string', function (string $value) {
    $env = Env::getRepository();
    $before = $env->get('CONCIERGE_OWNERS');
    $env->clear('CONCIERGE_OWNERS');
    $env->set('CONCIERGE_OWNERS', $value);

    try {
        $config = require __DIR__.'/../config/concierge.php';

        expect($config['owners'])->toBe([]);
    } finally {
        $env->clear('CONCIERGE_OWNERS');
        if ($before !== null) {
            $env->set('CONCIERGE_OWNERS', $before);
        }
    }
})->with(['true', 'false', 'null', '(null)']);

it('publishes only the config file and the package migrations', function () {
    // Providers keep what they publish in a static list, so another test that registered concierge with more features on must not leak in.
    (fn () => static::$publishes = static::$publishGroups = [])->bindTo(null, ServiceProvider::class)();
    app()->register(ConciergeServiceProvider::class, force: true);

    $published = collect(ServiceProvider::pathsToPublish(ConciergeServiceProvider::class))
        ->keys()
        ->map(fn (string $from) => basename($from))
        ->sort()
        ->values()
        ->all();

    expect($published)->toBe(['concierge.php', 'create_concierge_tables.php', 'create_concierge_tenant_invitations_table.php', 'create_concierge_user_accounts_table.php', 'create_signed_in_devices_table.php', 'stamp_tenant_tables.php', 'update_concierge_invitations_with_acceptor.php', 'update_concierge_invitations_with_message.php', 'update_concierge_invitations_with_scope.php', 'update_concierge_tables_to_plain_names.php', 'update_concierge_tenant_invitations_to_owner_invitations.php', 'update_invitations_with_send_failed_at.php', 'update_owner_invitations_with_foreign_key_indexes.php', 'update_tables_to_descriptive_names.php', 'update_tables_with_foreign_key_indexes.php']);
});

it('runs a published migration in place of the package\'s copy', function () {
    $database = sys_get_temp_dir().'/concierge-published-'.getmypid();
    @mkdir($database.'/migrations', recursive: true);
    copy(__DIR__.'/../database/migrations/create_concierge_tables.php', $database.'/migrations/2026_01_01_000000_create_concierge_tables.php');

    try {
        TestCase::$databasePath = $database;
        $this->refreshApplication();
        $paths = array_map('realpath', app('migrator')->paths());
    } finally {
        TestCase::$databasePath = null;
        array_map('unlink', glob($database.'/migrations/*.php'));
        rmdir($database.'/migrations');
        rmdir($database);
    }

    expect($paths)->not->toContain(realpath(__DIR__.'/../database/migrations/create_concierge_tables.php'))
        ->and($paths)->toContain(realpath(__DIR__.'/../database/migrations/update_tables_to_descriptive_names.php'));
});

it('publishes the package defaults under the concierge-config tag', function () {
    $this->artisan('vendor:publish', ['--tag' => 'concierge-config'])->assertSuccessful();

    expect(require config_path('concierge.php'))->toBe(require __DIR__.'/../config/concierge.php');
});

it('keeps host config values over package defaults', function () {
    config()->set('concierge.invitations.expires_after_days', 14);

    app()->register(ConciergeServiceProvider::class, force: true);

    expect(config('concierge.invitations.expires_after_days'))->toBe(14);
});

it('keeps the membership feature on by default, with its bindings, alias, command and migration', function () {
    expect(config('concierge.features.membership'))->toBeTrue()
        ->and(ConciergeServiceProvider::membershipEnabled())->toBeTrue()
        ->and(app('router')->getMiddleware())->toHaveKey('concierge.member')
        ->and(array_keys(Artisan::all()))->toContain('concierge:sync-roles')
        ->and(array_map('realpath', app('migrator')->paths()))->toContain(realpath(__DIR__.'/../database/migrations/create_concierge_tables.php'));
});

it('ships local login off, with no account, throttled and with no hard-coded redirect', function () {
    expect(config('concierge.local_login'))->toBe([
        'enabled' => false,
        'first_owner' => true,
        'account' => ['email' => null, 'name' => null, 'attributes' => []],
        'identity' => 'email',
        'guard' => null,
        'redirect' => null,
        'throttle' => 10,
    ]);
});
