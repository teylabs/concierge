<?php

namespace Tey\Concierge\Tests\Devices;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tey\Concierge\Tests\TestCase;

/**
 * Signed-in devices turned on (concierge.devices.enabled), so the middleware is on `web` and the sign-in and sign-out listeners run. Sessions
 * live in files under a directory of their own, and a `down` cache store refuses every call, as a cache server that is down does.
 */
class DevicesTestCase extends TestCase
{
    public string $sessions;

    public DownStore $down;

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('concierge.devices', ['enabled' => true, 'touch_minutes' => 5, 'country_header' => null, 'store' => null]);
    }

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        $this->sessions = sys_get_temp_dir().'/concierge-devices-'.bin2hex(random_bytes(4));
        mkdir($this->sessions.'/cache', 0777, true);

        tap($app['config'], function (Repository $config) {
            $config->set('session.driver', 'file');
            $config->set('session.files', $this->sessions);
            $config->set('session.cookie', 's');
            $config->set('session.lifetime', 120);
            $config->set('cache.default', 'array');
            $config->set('cache.stores.files', ['driver' => 'file', 'path' => $this->sessions.'/cache']);
            $config->set('cache.stores.down', ['driver' => 'down']);
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->down = $down = new DownStore;
        Cache::extend('down', static fn ($app) => $app['cache']->repository($down));
        $this->disableCookieEncryption();
        // The browsers read their session id from the cookie.
        EncryptCookies::except('s');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sessions);

        parent::tearDown();
    }
}
