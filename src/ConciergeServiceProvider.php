<?php

namespace Tey\Concierge;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Validated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Spatie\Multitenancy\Contracts\IsTenant;
use Tey\Concierge\Boost\ToolRegistrar;
use Tey\Concierge\Commands\DeactivateUserCommand;
use Tey\Concierge\Commands\ImportMembersCommand;
use Tey\Concierge\Commands\InstallCommand;
use Tey\Concierge\Commands\InviteCommand;
use Tey\Concierge\Commands\OwnersCommand;
use Tey\Concierge\Commands\PagesCommand;
use Tey\Concierge\Commands\RestoreUserCommand;
use Tey\Concierge\Commands\RolesCommand;
use Tey\Concierge\Commands\SyncRolesCommand;
use Tey\Concierge\Contracts\AccountGuard;
use Tey\Concierge\Contracts\AccountPolicy;
use Tey\Concierge\Contracts\GrantPolicy;
use Tey\Concierge\Contracts\Member;
use Tey\Concierge\Contracts\MembershipSource;
use Tey\Concierge\Contracts\PageResponder;
use Tey\Concierge\Contracts\RecentAuthentication;
use Tey\Concierge\Contracts\ScopedAccess;
use Tey\Concierge\Contracts\WorkspaceContext;
use Tey\Concierge\Devices\SignedInDevices;
use Tey\Concierge\Enums\Mode;
use Tey\Concierge\Enums\WorkspaceEngine;
use Tey\Concierge\Exceptions\UnsupportedConfiguration;
use Tey\Concierge\Http\Abilities;
use Tey\Concierge\Http\ConciergeRoutes;
use Tey\Concierge\Http\InertiaPageResponder;
use Tey\Concierge\Http\Middleware\EnsureAccountActive;
use Tey\Concierge\Http\Middleware\GuardSupportSession;
use Tey\Concierge\Http\Middleware\RefuseDuringSupportSession;
use Tey\Concierge\Http\Middleware\RequireActiveMembership;
use Tey\Concierge\Http\Middleware\RequireFreshAuthentication;
use Tey\Concierge\Http\Middleware\RequireScopedAccess;
use Tey\Concierge\Http\Middleware\RequireTwoFactor;
use Tey\Concierge\Http\Middleware\TrackSignedInDevice;
use Tey\Concierge\Http\Middleware\UseCurrentWorkspace;
use Tey\Concierge\Http\Middleware\WithinWorkspaceRls;
use Tey\Concierge\Install\AppInspector;
use Tey\Concierge\Kit\KitMembershipSource;
use Tey\Concierge\Kit\KitWorkspaceContext;
use Tey\Concierge\Listeners\EndSupportSessionOnLogout;
use Tey\Concierge\Listeners\RecordActivity;
use Tey\Concierge\Listeners\RefuseDeactivatedUser;
use Tey\Concierge\Listeners\SendMembershipMail;
use Tey\Concierge\Listeners\SendSecurityMail;
use Tey\Concierge\Listeners\VerifyEmailOnPasswordReset;
use Tey\Concierge\LocalAuth\LocalAuthServiceProvider;
use Tey\Concierge\Registration\RegistrationServiceProvider;
use Tey\Concierge\Scaffolding\ConciergeScaffolds;
use Tey\Concierge\Support\AppScope;
use Tey\Concierge\Support\ConciergeFrontend;
use Tey\Concierge\Support\ConciergeMembershipSource;
use Tey\Concierge\Support\ConfiguredAccountPolicy;
use Tey\Concierge\Support\ConfiguredGrantPolicy;
use Tey\Concierge\Support\InvitationHandoff;
use Tey\Concierge\Support\MembershipScopedAccess;
use Tey\Concierge\Support\OpenAccountGuard;
use Tey\Concierge\Support\PermissionWorkspaceContext;
use Tey\Concierge\Support\PlatformOwners;
use Tey\Concierge\Support\RequestMemo;
use Tey\Concierge\Support\SessionRecentAuthentication;
use Tey\Concierge\Support\SupportAwareRecentAuthentication;
use Tey\Concierge\Support\SupportSessions;
use Tey\Concierge\Support\UserDeletionGuard;
use Tey\Concierge\Tenancy\Console\RlsCheckCommand;
use Tey\Concierge\Tenancy\Console\RlsRoleCommand;
use Tey\Concierge\Tenancy\Rls;
use Tey\Concierge\Tenancy\RlsQueuedHandler;
use Tey\Concierge\Tenancy\RuntimeGrants;

class ConciergeServiceProvider extends PackageServiceProvider
{
    public const TENANT_INSPECT_LIMITER = 'concierge-tenant-invitation-inspect';

    public const TENANT_ACCEPT_LIMITER = 'concierge-tenant-invitation-accept';

    public const TENANT_INVITE_LIMITER = 'concierge-tenant-invitation-invite';

    public function configurePackage(Package $package): void
    {
        $package
            ->name('concierge')
            ->hasConfigFile();
    }

    /**
     * Whether this provider found concierge set up when it booted. Decided once,
     * at boot, so config another package merges while it registers counts.
     */
    protected bool $isSetUp = false;

    /**
     * Setup is decided here, at the start of boot, not at register: by then every
     * provider has registered, so a package that supplies concierge's config from
     * its own register() (after this one) is seen. Everything that depends on setup
     * (migrations, bindings, routes, middleware, listeners) follows from this.
     * Before setup the config stays publishable and nothing else exists.
     */
    public function bootingPackage(): void
    {
        $this->isSetUp = static::setUp();

        if (! $this->isSetUp) {
            return;
        }

        $this->configureSetUpPackage($this->package);
        $this->registerSetUpBindings();
    }

    /** Runs before the package's migrations are booted, so these are published and run as before. */
    protected function configureSetUpPackage(Package $package): void
    {
        $package->hasMigrations(['create_concierge_tables', 'create_concierge_user_accounts_table', 'update_concierge_invitations_with_message', 'update_concierge_invitations_with_acceptor', 'update_concierge_invitations_with_scope', 'update_concierge_tables_to_plain_names', 'update_invitations_with_send_failed_at', 'create_signed_in_devices_table', 'stamp_tenant_tables', 'update_tables_to_descriptive_names', 'update_tables_with_foreign_key_indexes']);

        if (static::tenantInvitationsEnabled()) {
            $package->hasMigrations(['create_concierge_tenant_invitations_table', 'update_concierge_tenant_invitations_to_owner_invitations', 'update_owner_invitations_with_foreign_key_indexes']);
        }

        if (static::supportAccessEnabled()) {
            $package->hasMigrations(['create_concierge_support_access_tables', 'update_support_access_tables_with_foreign_key_indexes']);
        }

        if (static::membershipEnabled()) {
            // Not runsMigrations(): it loads the package's copy beside a published one, and Laravel knows a migration by its file name, so
            // both would run. A file named <timestamp>_<its name>.php, as package-tools publishes it, stands in for the package's. Read when
            // the migrator is first used, so a web request never lists the folder.
            $this->callAfterResolving('migrator', function (Migrator $migrator) use ($package) {
                $published = array_map(fn (string $path) => preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($path, '.php')), glob(database_path('migrations/*.php')) ?: []);

                foreach (array_diff($package->migrationFileNames, $published) as $name) {
                    $migrator->path($package->basePath("/../database/migrations/{$name}.php"));
                }
            });
        }
    }

    /**
     * Concierge is set up once the host has its own config/concierge.php, which
     * every install made before 0.10 already has. Until then it registers no
     * migrations, routes, listeners or middleware. A host may force either state
     * with concierge.setup. It is read when the provider boots, after every
     * provider has registered, so another package may set it from its register().
     */
    public static function setUp(): bool
    {
        $setting = config('concierge.setup');

        return is_bool($setting) ? $setting : file_exists(config_path('concierge.php'));
    }

    /**
     * Membership is on unless the host sets concierge.features.membership to false,
     * e.g. an app that only wants the local-login feature and has no workspaces.
     */
    public static function membershipEnabled(): bool
    {
        return config('concierge.features.membership', true) !== false;
    }

    /**
     * Platform-level tenant invitations are opt-in: no table, limiter or Gate
     * definition exists until the host sets concierge.features.tenant_invitations.
     */
    public static function tenantInvitationsEnabled(): bool
    {
        return static::membershipEnabled() && config('concierge.features.tenant_invitations', false) === true;
    }

    /**
     * Support sessions are opt-in: no tables, middleware or Gate definition exist
     * until the host sets concierge.features.support_access.
     */
    public static function supportAccessEnabled(): bool
    {
        return static::membershipEnabled() && config('concierge.features.support_access', false) === true;
    }

    public function packageRegistered(): void
    {
        $this->app->bindIf(AppInspector::class, fn ($app) => new AppInspector($app->basePath(), $app->getNamespace().'Models\\'));

        // Registered whatever the setup state, since a provider can't be added
        // reliably once booting has begun; each does nothing until it finds
        // concierge set up when it boots.
        $this->app->register(LocalAuthServiceProvider::class);
        $this->app->register(RegistrationServiceProvider::class);
    }

    /**
     * Bound at boot, once setup is known, and only if not already bound, so a
     * host's own binding (made at register) still wins. Nothing is bound before setup.
     */
    protected function registerSetUpBindings(): void
    {
        if (! static::membershipEnabled()) {
            return;
        }

        // Resolved once here so an unknown concierge.mode fails at boot, not on first use.
        $mode = Mode::configured();

        // Tenant invitations provision a workspace per invitee, so they need workspaces.
        if ($mode === Mode::App && static::supportAccessEnabled()) {
            throw new UnsupportedConfiguration(
                "concierge.features.support_access needs concierge.mode = 'workspaces'; the mode is 'app'. Set 'features.support_access' => false or 'mode' => 'workspaces' in config/concierge.php."
            );
        }

        if ($mode === Mode::App && static::tenantInvitationsEnabled()) {
            throw new UnsupportedConfiguration(
                "concierge.features.tenant_invitations needs concierge.mode = 'workspaces'; the mode is 'app'. Set 'features.tenant_invitations' => false or 'mode' => 'workspaces' in config/concierge.php."
            );
        }

        $this->app->singletonIf(Concierge::class);
        $this->app->singletonIf(AppScope::class);
        $this->registerWorkspaceEngine($mode);
        $this->app->bindIf(GrantPolicy::class, ConfiguredGrantPolicy::class);
        $this->app->bindIf(ScopedAccess::class, MembershipScopedAccess::class);
        $this->app->bindIf(AccountPolicy::class, ConfiguredAccountPolicy::class);
        $this->app->bindIf(RecentAuthentication::class, SessionRecentAuthentication::class);
        if (static::supportAccessEnabled()) {
            // Whatever the host binds, a support session never counts as recently authenticated.
            $this->app->extend(RecentAuthentication::class, fn (RecentAuthentication $inner) => $inner instanceof SupportAwareRecentAuthentication ? $inner : new SupportAwareRecentAuthentication($inner));
        }
        $this->app->bindIf(AccountGuard::class, OpenAccountGuard::class);
        $this->app->bindIf(PageResponder::class, InertiaPageResponder::class);
    }

    /**
     * App mode has no workspace to run in. In workspace mode a starter kit's teams
     * are read through the kit adapter, and concierge's own engine keeps the
     * Spatie-teams context. Hosts may still bind their own.
     */
    protected function registerWorkspaceEngine(Mode $mode): void
    {
        $kit = $mode === Mode::Workspaces && WorkspaceEngine::configured() === WorkspaceEngine::Kit;

        $this->app->scopedIf(RequestMemo::class);
        $this->app->scopedIf(WorkspaceContext::class, match (true) {
            $mode === Mode::App => AppScope::class,
            $kit => KitWorkspaceContext::class,
            default => PermissionWorkspaceContext::class,
        });
        $this->app->bindIf(MembershipSource::class, $kit ? KitMembershipSource::class : ConciergeMembershipSource::class);
    }

    public function packageBooted(): void
    {
        ToolRegistrar::register($this->app);

        if (! $this->isSetUp) {
            AboutCommand::add('Concierge', fn () => [
                'Setup' => '<fg=yellow;options=bold>Not set up: run php artisan concierge:install</>',
            ]);

            if ($this->app->runningInConsole()) {
                $this->commands([InstallCommand::class]);
            }

            return;
        }

        // A reset through the emailed link proves the mailbox (README: Security).
        Event::listen(PasswordReset::class, VerifyEmailOnPasswordReset::class);
        RequestMemo::listen($this->app);
        // Checked in every set-up app, so a devices block Concierge can't honour never boots quietly.
        SignedInDevices::validate();
        // About the account, not a membership, so on in local-login-only apps too.
        SendSecurityMail::register();

        if (! static::membershipEnabled()) {
            // Concierge's migrations, signed_in_devices among them, run only with membership on.
            if (SignedInDevices::enabled()) {
                throw new UnsupportedConfiguration('concierge.devices.enabled needs concierge.features.membership, which runs the signed_in_devices migration. Turn membership on, or set concierge.devices.enabled to false.');
            }

            return;
        }

        $this->app->make(Router::class)->aliasMiddleware('concierge.member', RequireActiveMembership::class);
        $this->app->make(Router::class)->aliasMiddleware('concierge.active', EnsureAccountActive::class);
        $this->app->make(Router::class)->aliasMiddleware('concierge.scoped', RequireScopedAccess::class);
        $this->bootTenancy();
        RecordActivity::register();
        SendMembershipMail::register();
        $this->bootDevices();
        Event::listen(Validated::class, RefuseDeactivatedUser::class);
        Event::listen(Login::class, [InvitationHandoff::class, 'resume']);
        // The handoff encrypts itself, so a host's cookie encryption must leave it alone.
        EncryptCookies::except(InvitationHandoff::COOKIE);
        UserDeletionGuard::register();

        AboutCommand::add('Concierge', fn () => array_filter([
            'Setup' => 'Done',
            'Mode' => Mode::configured()->value,
            'Workspace engine' => Mode::configured() === Mode::Workspaces ? WorkspaceEngine::configured()->value : null,
            'Deprecated' => Mode::inferred()
                ? "<fg=yellow;options=bold>Mode inferred from models.workspace; set 'mode' => 'workspaces' in config/concierge.php before 1.0</>"
                : null,
        ]));

        if (static::tenantInvitationsEnabled()) {
            $this->bootTenantInvitations();
        }

        if (static::supportAccessEnabled()) {
            $this->bootSupportAccess();
        }

        ConciergeFrontend::register($this->app->basePath());

        // Off unless the app's config says so; concierge:install writes it.
        if (ConciergeRoutes::enabled()) {
            Abilities::define();
            ConciergeRoutes::register($this->app->make(Router::class));
        }

        if ($this->app->runningInConsole()) {
            $this->commands([DeactivateUserCommand::class, ImportMembersCommand::class, InstallCommand::class, InviteCommand::class, OwnersCommand::class, PagesCommand::class, RestoreUserCommand::class, RolesCommand::class, SyncRolesCommand::class]);
            ConciergeScaffolds::register();
        }
    }

    /**
     * Row-level security (opt-in, PostgreSQL only): the concierge.rls middleware, the runtime role command, the remembered transaction setting
     * kept honest, and the runtime role granted again after every migrate.
     */
    protected function bootTenancy(): void
    {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('concierge.rls', WithinWorkspaceRls::class);
        // One name for an app's workspace routes: the session's current workspace, an active membership in it, and RLS for the request.
        $router->middlewareGroup('concierge.workspace', [UseCurrentWorkspace::class, 'concierge.member', 'concierge.rls']);
        $router->aliasMiddleware('concierge.fresh', RequireFreshAuthentication::class);
        $router->aliasMiddleware('concierge.two-factor', RequireTwoFactor::class);
        // Ahead of route-model binding, which Laravel otherwise runs first: a bound record on a protected table is looked up inside the
        // workspace's RLS transaction, and a non-member is refused before any lookup.
        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel): void {
            if ($kernel instanceof Kernel) {
                foreach ([UseCurrentWorkspace::class, RequireActiveMembership::class, WithinWorkspaceRls::class] as $middleware) {
                    $kernel->addToMiddlewarePriorityBefore(SubstituteBindings::class, $middleware);
                }
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([RlsRoleCommand::class, RlsCheckCommand::class]);
        }

        if (! config('concierge.tenancy.rls.enabled', false)) {
            return;
        }

        // A new outermost transaction, the outermost commit and any rollback can change the setting behind Rls's back, as can raw SQL that names it.
        Event::listen([TransactionBeginning::class, TransactionCommitted::class, TransactionRolledBack::class], static function (TransactionBeginning|TransactionCommitted|TransactionRolledBack $event): void {
            if ($event instanceof TransactionRolledBack || $event->connection->transactionLevel() <= ($event instanceof TransactionBeginning ? 1 : 0)) {
                Rls::forget($event->connection);
            }
        });
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query): void {
            if (Rls::touches($query->sql)) {
                Rls::forget($query->connection);
            }
        });
        // With spatie/laravel-multitenancy, a tenant-aware job runs inside its workspace's RLS transaction and fails closed without one.
        if (interface_exists(IsTenant::class)) {
            $this->app->bind(CallQueuedHandler::class, RlsQueuedHandler::class);
        }
        // Read now: migrate --database makes the migrator the default connection.
        $grants = new RuntimeGrants(Rls::connection());
        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], [$grants, 'handle']);
    }

    /**
     * Signed-in devices (opt-in): the concierge.devices middleware for an app to place, and with concierge.devices.enabled on, that middleware
     * on `web` and the sign-in and sign-out listeners.
     */
    protected function bootDevices(): void
    {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('concierge.devices', TrackSignedInDevice::class);

        if (! SignedInDevices::enabled()) {
            return;
        }

        // Through the HTTP kernel when there is one, as for the support session guard.
        $router->pushMiddlewareToGroup('web', TrackSignedInDevice::class);
        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel): void {
            if ($kernel instanceof Kernel) {
                $kernel->appendMiddlewareToGroup('web', TrackSignedInDevice::class);
            }
        });
        SignedInDevices::listen($this->app->make('events'));
    }

    /**
     * The guard runs on every web request; concierge.unsupported is for the host's
     * routes support must not use. The ability falls back to the platform owners list.
     */
    protected function bootSupportAccess(): void
    {
        $router = $this->app->make(Router::class);
        // Through the HTTP kernel when there is one, which syncs its groups to the router and would drop a push made on the router alone.
        $router->pushMiddlewareToGroup('web', GuardSupportSession::class);
        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel): void {
            if ($kernel instanceof Kernel) {
                $kernel->appendMiddlewareToGroup('web', GuardSupportSession::class);
            }
        });
        $router->aliasMiddleware('concierge.unsupported', RefuseDuringSupportSession::class);
        Event::listen(Logout::class, EndSupportSessionOnLogout::class);

        if (! Gate::has(SupportSessions::ability())) {
            Gate::define(SupportSessions::ability(), fn ($user) => $user instanceof Member && PlatformOwners::listed($user));
        }
    }

    /**
     * Rate limiters are named for the host to apply to its own tenant-less routes;
     * the package registers no tenant routes. Keys combine IP, token hash and user id.
     */
    protected function bootTenantInvitations(): void
    {
        $limit = fn (string $key, int $default) => (int) config("concierge.tenant_invitations.throttle.{$key}", $default);

        RateLimiter::for(self::TENANT_INSPECT_LIMITER, fn (Request $request) => [
            Limit::perMinute($limit('inspect', 30))->by('ip:'.$request->ip()),
            Limit::perMinute($limit('inspect', 30))->by('token:'.hash('sha256', (string) $request->route('token'))),
        ]);

        RateLimiter::for(self::TENANT_ACCEPT_LIMITER, fn (Request $request) => array_filter([
            Limit::perMinute($limit('accept', 10))->by('ip:'.$request->ip()),
            Limit::perMinute($limit('accept', 10))->by('token:'.hash('sha256', (string) $request->route('token'))),
            $request->user() ? Limit::perMinute($limit('accept', 10))->by('user:'.$request->user()->getAuthIdentifier()) : null,
        ]));

        RateLimiter::for(self::TENANT_INVITE_LIMITER, fn (Request $request) => Limit::perMinute($limit('invite', 20))
            ->by('actor:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // A host that defines the ability itself (before or after this) wins.
        if (! Gate::has(PlatformOwners::ability())) {
            Gate::define(PlatformOwners::ability(), fn ($user) => $user instanceof Member && PlatformOwners::listed($user));
        }
    }
}
