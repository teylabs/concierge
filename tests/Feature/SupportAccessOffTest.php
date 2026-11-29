<?php

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Schema;
use Tey\Concierge\Http\Middleware\GuardSupportSession;

it('adds no tables, middleware or alias while support access is off', function () {
    $router = app(Router::class);

    expect(Schema::hasTable('support_grants'))->toBeFalse()
        ->and(Schema::hasTable('support_sessions'))->toBeFalse()
        ->and($router->getMiddlewareGroups()['web'] ?? [])->not->toContain(GuardSupportSession::class)
        ->and($router->getMiddleware())->not->toHaveKey('concierge.unsupported');
});
