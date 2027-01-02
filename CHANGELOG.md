# Changelog

All notable changes to `concierge` will be documented in this file.

## \[0.20.9\] - 2027-01-02

- Signed-in devices and security mail name the browser a person uses. Firefox and Edge on an iPhone showed as Safari, and Samsung Internet, Edge on Android and Vivaldi on Android showed as Chrome; Opera on iPhone is named too. A wrong name in a security email can look like someone else's sign-in.

### Known limit

Brave, Vivaldi on desktop and an iPad asking for desktop sites send another browser's user agent unchanged, so they still show as Chrome, or as Safari on macOS. The server can't tell them apart.

### Upgrading

Nothing to do. Rows stored before the upgrade keep their old browser name until that device signs in again.

## \[0.20.8\] - 2026-12-28

- With row-level security on, a tenant-aware queued job that carries a model from a protected table can load it. Laravel restores a job's models before its middleware and `handle()` run, and Concierge set the workspace only around those, so the model read as missing and the job failed with `ModelNotFoundException`. The job is now restored inside its workspace too.
- Signing a device out inside a transaction of your own waits for that transaction to commit. Before, the session ended at once, so a rollback brought back the device's row but left it signed out. Inside your transaction, `signOutDevice()` returns `SignedOut`, which then means "once it commits".

### Known limit

With row-level security on, a queued notification or mailable that carries a model from a protected table still can't run in a worker: spatie/laravel-multitenancy restores it to decide whether it is tenant-aware, before Concierge can set the workspace. Pass the model's key and load it in the notification instead.

### Upgrading

Nothing to do.

## \[0.20.7\] - 2026-12-26

- A migration your app published runs in place of Concierge's own copy. Before, Concierge loaded its copies beside the published ones, and Laravel knows a migration by its file name, so after `php artisan vendor:publish --tag=concierge-migrations` both ran and `migrate` failed on duplicate tables. Fresh installs that publish, such as new apps, hit it first.
- Concierge lists `database/migrations` only when the migrator is first used, so web requests never do.

### Upgrading

Nothing to do if your app doesn't publish Concierge's migrations.

- Publish only before a migration has run, never after: Laravel treats a copy published later as a new migration. A migration added in a later release, or by turning on a feature, runs from the package. If you published after migrating, delete the published copies.
- Concierge treats any file in `database/migrations` named `<timestamp>_<its migration name>.php` as its published copy. If one of your own migrations uses such a name, such as `..._stamp_tenant_tables.php`, rename it before upgrading, or Concierge's migration won't run.

## \[0.20.6\] - 2026-12-26

- Concierge's foreign keys get indexes. 22 foreign keys on its tables had none, so deleting a user or workspace, or following an invitation or grant, scanned the table on PostgreSQL and SQLite. Three new migrations add `<table>_<column>_index` for each: one for the membership tables, and one each for owner invitations and support access, which run with their feature. A key that an index already leads with is skipped, so MySQL and MariaDB (which index foreign keys themselves) and apps where the starter kit's matching migration ran first get nothing new. Rolling back leaves the indexes in place.

### Upgrading

Run `php artisan migrate`. If you publish Concierge's migrations, publish them again to get the new ones.

On PostgreSQL, Laravel runs each migration in a transaction, and building an index blocks writes to its table until it finishes. At Concierge's usual table sizes that takes seconds. On a large install, run the migration in a quiet window.

## \[0.20.5\] - 2026-12-23

- A fresh `php artisan migrate` in workspace mode now works on MySQL and MariaDB. The membership scopes unique index had a generated name of 75 characters, past their limit of 64 (error 1059). It is now named `membership_scopes_active_unique`. PostgreSQL and SQLite apps are unaffected, and installs that already ran the migration keep their index.
- Transferring ownership to a member whose account is soft-deleted is denied (`recipient_invalid`) again, instead of failing with an error, under PHPStan 2.4's stricter checks.

### Upgrading

Nothing to do on PostgreSQL or SQLite.

A MySQL or MariaDB app in workspace mode that already hit error 1059 is left half-migrated: `concierge_membership_scopes`, `concierge_invitations.scope_type` and `scope_id`, and `concierge_memberships.guest` exist, but the migration isn't recorded, so a plain `migrate` then fails with error 1060 (duplicate column). Those apps never had a working install, so either run `php artisan migrate:fresh`, or drop `concierge_membership_scopes` and those three columns and run `php artisan migrate` again.

## \[0.20.4\] - 2026-12-21

- The published `config/concierge.php` reads `CONCIERGE_OWNERS` only when it is a string, so apps that run PHPStan on their config at a strict level no longer fail on it; any other value reads as no owners (#206). A max-level PHPStan check on `config/` now runs in CI.
- Weekly dependency round: npm dependencies updated within their ranges (#207).

No upgrade steps. Apps that published the config can copy the new `owners` line, and can drop any `(string)` cast they added.

## \[0.20.3\] - 2026-12-21

`concierge.two-factor` now flashes `RequireTwoFactor::REASON` (`concierge.two_factor_required`, true) when it sends someone to the two-factor setup page, so the page can say why they were sent there (#205). No upgrade steps.

## \[0.20.2\] - 2026-12-21

Security mail fixes from Hubvertical rehearsal run 5 (#204):

- The notice no longer reads "turned on on Mon, …". It says what changed in one line ("Two-factor authentication was turned on.") and when in the next ("When: Mon, Dec 21, 2026 9:00 AM EST.").
- The time is shown in the person's own `timezone` attribute when PHP knows the zone (aliases included), else in their current workspace's (the `timezone` from `Concierge::mailSenderUsing()`, for the workspace in context or the one the session last worked in), else in `app.timezone`, always with the zone's abbreviation. A user model with no `timezone` attribute is fine, even with strict models.

No upgrade steps. Tests that match the old first line of security mail should expect the two lines above.

## \[0.20.1\] - 2026-12-21

Fixes from Hubvertical rehearsal run 4 (#203):

- A member deleting their own account no longer ends in a 500. When the actor no longer exists, the audit entry is written with no causer, and their id stays in the properties.
- Sign-ins and sign-outs are no longer written to a stamped `activity_log`, where every workspace could read them. Signed-in devices keep that record instead.
- Someone who registers through a member invitation is sent back to the invitation afterwards. `concierge.two-factor` keeps the page it turned away as the intended URL, so a setup page that ends with `redirect()->intended()` returns there.
- Setting a first password from a `SetPasswordNotification` welcome link no longer sends "Your password was changed".
- Workspace mail passes `$workspaceId` to its view (and in `toArray()`) next to `$workspaceName`, so a layout can print that workspace's own details, such as its mailing address. It is null for app-wide mail.

No upgrade steps are needed.

## \[0.20.0\] - 2026-12-20

Four of Concierge's tables take names that say what they hold, so an app's own `memberships` or `invitations` never collides with them (#202):

- `memberships` → `workspace_memberships`
- `ownerships` → `workspace_ownerships`
- `invitations` → `member_invitations`
- `account_statuses` → `user_statuses`

Every other table keeps its name, including `membership_scopes`, `owner_invitations`, `support_grants`, `support_sessions` and every third-party table.

### Upgrade

- Run `php artisan migrate`. If you publish Concierge's migrations, publish again to get `update_tables_to_descriptive_names`.
- The migration renames a table only when it has Concierge's columns, keeping rows, keys and foreign keys. An app's own table under an old name is left alone.
- It refuses, renaming nothing, when one of the new names is already taken. Rename or drop that table, then migrate again.
- Update raw queries, `DB::table()` calls, validation rules such as `exists:invitations,...`, and RLS exception lists that name the old tables. Code that goes through Concierge's models needs no change.

## \[0.19.5\] - 2026-12-20

- `Concierge::inWorkspace()` enters a Spatie tenant's workspace only once when `Tenancy\Tasks\ConciergeContextTask` is a switch task. Before, a job that isn't tenant-aware, run synchronously inside, still saw the workspace and permission team. It now sees neither, and both come back once it ends.
- `RlsQueuedHandler` takes a tenant-aware job's workspace only from Spatie's current tenant when the app has a Spatie tenant model. A context left over from the caller no longer stands in, so such a job with no tenant fails with `rls_workspace_required`. Apps without a Spatie tenant model still use Concierge's current workspace.

### Upgrade

- Nothing to do. If a plain (not tenant-aware) job relied on seeing the workspace when dispatched synchronously inside `inWorkspace()`, mark it `TenantAware`.

## \[0.19.4\] - 2026-12-20

- A member who owns no workspace can delete their account. Deleting the user row ends each open membership as if they left (roles and scopes go, `MembershipRemoved` is dispatched), then deletes their membership rows and scopes. References from ownerships and accepted invitations are set to null. Before this, the delete failed on the foreign key from `memberships.user_id`.

### Upgrade

- Run your delete-account action in a database transaction. Concierge locks the user row while it ends the memberships, so a membership added at the same moment can't stop the delete halfway.
- A soft delete still keeps the memberships, so a restore brings them back. The kit engine keeps its own team rows.

## \[0.19.3\] - 2026-12-20

- Membership mail and workspace invitations pass the workspace's name to their mail view as `$workspaceName`. A published mail layout can show the practice in the header with `{{ $workspaceName ?? config('app.name') }}`, in place of Laravel's default `config('app.name')`.

### Upgrade

- Nothing renders differently until your layout uses `$workspaceName`. Security mail has no workspace and keeps the app's name.

## \[0.19.2\] - 2026-12-20

- `Rls::stamp(..., fill: false)`: the trigger never fills an empty `workspace_id` from the transaction, so a row the app wrote without one is refused (`workspace_required`). Use it where your code stamps rows itself, such as a media model that copies `workspace_id` from its owner. A record the current workspace can't see then gives a refused write, not a row stamped with the wrong workspace.

### Upgrade

- Nothing changes by default. To opt in on a table Concierge already stamped, call `Rls::stamp('media', shared: [...], fill: false)` in a migration of your own.

## \[0.19.1\] - 2026-12-20

- Security mail sends two-factor turned on as `two_factor_confirmed`, the kit's SecurityNotice type, so an app moving from the kit's notices keeps its key. `two_factor_enabled`, v0.19.0's name, is still accepted.

### Upgrade

- If your app matched on `two_factor_enabled`, match on `two_factor_confirmed` too.

## \[0.19.0\] - 2026-12-20

Membership and security mail, both off by default so an upgrading app sends nothing new.

### Added

- Membership mail (`notifications.membership`). The person a change is about hears of it, unless they made it themselves:
  
  - `MemberRolesChangedNotification`, `MembershipRemovedNotification`, `MembershipSuspendedNotification` (with the reason), `MembershipReinstatedNotification` and `OwnershipTransferredNotification`, in category `membership`;
  - `InvitationAcceptedNotification`, in category `people`, sent to the inviter for workspace and app-wide invitations alike.
  
- Security mail (`notifications.security`). One `SecurityNoticeNotification` per change to how a person signs in, with when and from where:
  
  - a new password, and a new email address (sent to the old address);
  - two-factor turned on or off, and new recovery codes;
  - a passkey added or removed;
  - a device signed out, or all other devices signed out.
    It is in the locked `security` category, always mailed, and on in local-login-only apps too.
  
- `Concierge::mailSenderUsing(fn (Workspace $workspace) => MailIdentity)` sends a workspace's mail as that workspace. Invitations fall back to it.
  
- `Concierge::notificationChannelsUsing(fn ($notifiable, $notification) => [...])` lets the app's notification preferences pick channels by `notificationCategory()`.
  

### Upgrade

- Nothing is sent until you turn on `notifications.membership` or `notifications.security`. With a published `config/concierge.php`, add the `notifications` block.
- Every notification is queued and built on `MailMessage`, so your mail layout and markdown theme apply.

## \[0.18.0\] - 2026-12-20

Concierge's half of the Hubvertical readiness scope: tenancy on spatie/laravel-multitenancy, tables a package writes stamped with their workspace, an audit trail on spatie/laravel-activitylog, and the sole-owner rule before account deletion.

### Added

- `Tey\Concierge\Tenancy\Tasks\ConciergeContextTask` and `FlushFeatureCacheTask`, switch-tenant tasks for spatie/laravel-multitenancy. The first makes the current tenant Concierge's current workspace and permission team; the second flushes Laravel Pennant when the workspace changes.
- `Tey\Concierge\Tenancy\RlsQueuedHandler`, bound as the queue's job runner when RLS is on and Spatie multitenancy is installed. A tenant-aware job runs inside its workspace's RLS transaction and fails closed (`rls_workspace_required`) without one. Any other job runs with no workspace id, even when dispatched synchronously inside a workspace.
- `Rls::stamp($table, shared: [...], typeColumn: ...)` and `Rls::unstamp()`. They add `workspace_id` with a trigger that fills it from the transaction, refuse rows written outside a workspace (`workspace_required`) and protect the table. Shared types (such as a person's avatar) stay visible to every workspace. A row that existed before stamping is shown to no workspace until it is backfilled, unless its type is shared.
- A migration that stamps the tables in `tenancy.rls.tenant_tables` with RLS on: `media` and `activity_log` by default.
- `concierge:rls:check` fails while a tenant table exists without `workspace_id`.
- Audit trail: with spatie/laravel-activitylog installed and migrated, Concierge's events and every sign-in and sign-out are written to the `concierge` log (`audit.enabled`).
- `Concierge::assertCanDeleteAccount($user)`.
- README: backup role and restore runbook for row-level security.

### Changed

- `Concierge::inWorkspace()` takes a workspace id. It makes a Spatie tenant current through `execute()`, and dispatches a returned pending dispatch, chain or batch inside the workspace, returning null with a warning.
- Deleting the account of a workspace owner is refused with a validation error on `password`. This covers the starter kit's teams engine too. App-wide, the last owner was already refused.

### Upgrade

- New suggests: spatie/laravel-multitenancy, spatie/laravel-activitylog, laravel/pennant. Nothing changes until you install them.
- With RLS on, run `php artisan migrate` on the admin connection. It stamps `media` and `activity_log` if they exist. Seeders and imports that write those tables then run inside `Concierge::inWorkspace()`. Backfill `workspace_id` on rows that existed before, of types that aren't shared.
- Transfer ownership before deleting a workspace owner's account.
- Kit apps: nothing changes until the kit switches its tasks and handler to these classes.

## \[0.17.0\] - 2026-12-20

### Added

- **Invitations sent as the workspace:** `Concierge::invitationSenderUsing(fn (Invitation $invitation) => new MailIdentity(...))` sets the sender, reply-to, sign-off and timezone of workspace invitations. The expiry is shown in that timezone, else `app.timezone`, and always names its zone.
- `Registration::invitedEmail()` gives the app's register page the invited email to prefill. The invitation page's `register` link now carries `?invitation=<token>`.

### Changed

- `concierge:owners` welcomes a new owner with "Set your password for <workspace>" (`SetPasswordNotification`) instead of Laravel's reset mail. It uses the same broker token and throttle. A user model without the Notifiable trait keeps its own reset notification.
- README: roles are the app's to name, and an invite-only app should set registration to `invitation`.

### Upgrade

Tests that assert `ResetPassword` for `concierge:owners` should assert `SetPasswordNotification` instead. The default roles and registration mode are unchanged.

## \[0.16.1\] - 2026-12-20

### Fixed

- **`concierge:rls:check` no longer reports Concierge's own tables** (#192). These are `memberships`, `membership_scopes`, `ownerships`, `invitations`, `owner_invitations`, `support_grants` and `support_sessions`, under their configured names. Spatie's role tables are left out too when its team key is the RLS column. Concierge reads these before a workspace is set, or with none, so they can't be protected. A fresh install with `tenancy.rls.except` empty now passes once the app's own workspace tables are protected.
- **Route-model binding runs inside `concierge.workspace`** (#193). Before, Laravel bound route models before the group ran, so a record on a protected table 404ed for its own workspace. Concierge now puts the current workspace, membership and RLS middleware ahead of `SubstituteBindings`.
- **`Rls::protect()` and `unprotect()` do nothing when the migration runs on another driver** (#193), such as an app's SQLite tests. They no longer open the PostgreSQL admin connection there.

### Upgrade

You can drop these workarounds:

- Concierge's tables from `tenancy.rls.except`;
- the `prependToPriorityList(SubstituteBindings::class, …)` lines in `bootstrap/app.php`;
- any `DB::getDriverName() === 'pgsql'` guard around `Rls::protect()`.

## \[0.16.0\] - 2026-12-19

### Added

- **Signed-in devices** (opt-in with `devices.enabled`, or the `concierge.devices` middleware): one row per signed-in session, on every session driver. The API is `Concierge::devicesOf($user)`, `signOutDevice($user, $id)` and `signOutOtherDevices($user)`. A signed-out device is cut off on its next request. The table is the kit's `signed_in_devices` schema, so a kit app keeps its table and rows. Prune it with `model:prune --model=Tey\Concierge\Models\SignedInDevice`.
- **`php artisan concierge:rls:check`**, the production-readiness check for row-level security. It fails (exit 1) when the runtime role is a superuser, has `BYPASSRLS` or owns a table, or when a workspace table is unprotected or ungranted. With `--require` it also fails while RLS is off.
- **README: Database role setup**, from the database's two logins to the check before going live.

### Changed

- `concierge:rls:role` grants table by table, so an owner login that isn't a superuser (Laravel Cloud, Neon) works. It names any table another role owns.

### Upgrade

Run `php artisan migrate`. It creates `signed_in_devices`, or keeps a kit app's table. With RLS on, add `php artisan concierge:rls:check --require` to your deploy steps. `devices.enabled` needs `features.membership` on.

## \[0.15.0\] - 2026-12-19

### Added

- **Row-level security (PostgreSQL, opt-in):** `Tey\Concierge\Tenancy\Rls` protects workspace tables in migrations (`Rls::protect('notes')`) and runs code inside one workspace (`Rls::within`). It also reports a runtime role that would bypass the policies (`Rls::problems()`). The `concierge.rls` middleware and `php artisan concierge:rls:role`, with `--json` and `--dry-run`, come with it. The runtime role is granted new tables after every migrate. Config is `tenancy.rls.*`. A kit app can keep its `kit.workspace_id` setting and `kit_workspace` policies.
- `Concierge::inWorkspace($workspace, fn () => ...)` runs jobs, commands and MCP tools in the workspace context and its RLS together.
- **Switching:** `Concierge::switchTo($user, $workspace)` remembers the session's workspace for active members only. `Concierge::workspacesOf($user)` lists the user's workspaces. `WorkspaceMember::$guest` marks scoped (household) access.
- **The `concierge.workspace` middleware group:** the session's current workspace, then `concierge.member`, then `concierge.rls`.
- **`concierge.fresh`:** a sensitive route needs a recent password or two-factor confirmation. Record a two-factor confirmation with `Concierge::confirmedTwoFactor($user)`. The redirect target is `fresh_check_route`.
- **`concierge.two-factor`:** with `two_factor.required` on, a user without confirmed two-factor is sent to `two_factor.setup_route`. It fails closed on a bad setting or a missing route.

### Upgrade

Nothing changes until you opt in. `WorkspaceMember` has a new trailing constructor argument, `guest`, which defaults to false. `switchTo()` refuses the kit engine, where the kit keeps the current team.

## \[0.14.1\] - 2026-12-07

### Fixed

- With `invitations.match_email` false, an account that is already an active member no longer consumes an invitation sent to another address. Inspecting and accepting it return `WrongAccount`, and the invitation stays pending for the address it was sent to. A non-member with another address can still join as itself.

## \[0.14.0\] - 2026-11-29

An invitation whose email could not be sent is now marked, so the People page says "Couldn't send" instead of "Not sent yet". When the delivery job runs out of retries, `DeliverInvitation::failed()` stamps a new `send_failed_at` on the invitation, and the next successful send clears it. A resent invitation is left alone, because the stamp only applies to the job's own generation. Each row in the members index has a new `deliveryState`: `not_sent`, `sent`, or `failed` when the last failure is newer than the last send. Owner (tenant) invitations, which the People page doesn't list, aren't covered.

### Upgrading

- Run `php artisan migrate`. The new migration `update_invitations_with_send_failed_at` adds a nullable `send_failed_at` column to `invitations`, in both modes.
- `Tey\Concierge\Data\UI\InvitationRow` has a new required constructor argument, `deliveryState`, after `lastSentAt`. Code that builds an `InvitationRow` by hand must pass one. The generated TypeScript type gains `deliveryState: string`.

Verified: new tests cover the job's failure stamp, the generation guard, clearing on a successful send, and all three delivery states in the members index. Full suite on SQLite and PostgreSQL 18, PHPStan, Pint, the TypeScript contract and browser checks, and a clean `concierge:install` on the Vue starter kit pass.

## \[0.13.1\] - 2026-11-29

Each account is now read once per request instead of once per check. `AppScope::account()`, which `Concierge::account()`, the `concierge.active` and `concierge.member` middleware and the account policies all use, remembers the account in `RequestMemo`. Any write to the accounts table, such as a deactivation or restore, forgets it in the same request, so the next read is fresh. Closes #164 and #165.

Verified: a request through both middleware plus one `account()` call reads the accounts table once; it read it three times before. A second test reads the account before and after a deactivation and a restore in the same request, and goes stale if the table isn't watched. Full suite, PHPStan and Pint pass.

### What's Changed

* Let the designated lead agent merge and tag with owner approval by @jaspertey in https://github.com/teylabs/concierge/pull/175
* Bump minimatch and vue-tsc by @dependabot\[bot\] in https://github.com/teylabs/concierge/pull/168
* Read each account once per request by @jaspertey in https://github.com/teylabs/concierge/pull/176

**Full Changelog**: https://github.com/teylabs/concierge/compare/v0.13.0...v0.13.1

## \[0.13.0\] - 2026-11-29

Support sessions: a workspace owner can let support sign in as them for a set time, and every such sign-in is recorded. Off by default; workspace mode only.

- `features.support_access` (default `false`) and a `support_access` config block: `ability` (`concierge.support`, falling back to `tenant_invitations.platform_owners`), `default_minutes` 60, `max_minutes` 240, `end_url`.
- New migration, registered only when the feature is on: `support_grants` (the owner's window) and `support_sessions` (operator, user, start, end, end reason).
- Actions: `AllowSupportAccess` (owner only, replaces any open grant), `RevokeSupportAccess` (ends live sessions as `revoked`), `StartSupportSession` (needs the ability, an open grant, a different person and an active account; signs in as the owner and regenerates the session) and `EndSupportSession` (signs the operator back in). Signing out ends a session as `signed_out`.
- Events, dispatched after commit with plain values: `SupportAccessAllowed`, `SupportAccessRevoked`, `SupportSessionStarted`, `SupportSessionEnded`.
- `GuardSupportSession` on the web group ends an expired or revoked session and redirects to `end_url` (409 for JSON). Stateful API groups need it added too.
- `concierge.unsupported` middleware returns 403 during a session; put it on the app's password, two-factor, email, token and OAuth routes.
- A support session is never recently authenticated, so ownership transfer and other confirmed steps are refused.
- App-wide mode with the feature on fails at boot with `UnsupportedConfiguration`.

No routes or pages ship. The app adds the owner's switch, the operator's start button and a banner from `SupportSessions::current()`.

### Consent fix found in review

An earlier draft let a support session invite the operator's own email into the owner's workspace and keep access after the grant ended. Now every action that changes who has access refuses during a session with `in_support_session`: invitations (invite, resend, copy link, accept, revoke), roles, suspend, reinstate, remove, ownership transfer, and user update, deactivate and restore. A test fails if a new access-changing action skips the guard. A session covers every workspace the owner belongs to.

### Upgrading

Nothing changes unless you set `features.support_access` to `true`. Then run `php artisan migrate` and add the owner and operator screens.

Verified: full suite 898 passed (SQLite) and 906 passed (PostgreSQL 18); PHPStan and Pint clean; CI green on the merge commit, including the fresh `concierge:install` on the Vue starter kit.

## \[0.12.1\] - 2026-11-27

Locks::memberships() now eager-loads each membership's user, so TransferOwnership reading the recipient's email no longer lazy-loads. Apps with Model::preventLazyLoading() threw LazyLoadingViolationException on every transfer.

Verified: a new OwnershipTest case runs a transfer with lazy loading prevented. It fails on main with LazyLoadingViolationException and passes here. Full suite, PHPStan and Pint pass.

## \[0.12.0\] - 2026-11-27

Concierge's tables drop the `concierge_` prefix:

| Old | New |
|---|---|
| `concierge_memberships` | `memberships` |
| `concierge_membership_scopes` | `membership_scopes` |
| `concierge_ownerships` | `ownerships` |
| `concierge_invitations` | `invitations` |
| `concierge_accounts` | `account_statuses` |
| `concierge_tenant_invitations` | `owner_invitations` |

Two new migrations rename them; released migrations are unchanged, so a fresh install creates the old names and renames them. `update_concierge_tables_to_plain_names` renames the five always-present tables and refuses, before renaming anything, when a new name is already taken. `update_concierge_tenant_invitations_to_owner_invitations` is registered with tenant invitations, after that table's own migration, so an app that turns them on later still ends on the new name. Rows, keys and foreign keys move with each table. Index and sequence names keep their old prefix.

Verified: the full suite (885 passed), PHPStan and Pint. `tests/Feature/PlainTableNamesTest.php` covers a fresh install, an upgrade moving rows, and both refusals.

### Upgrading

Run `php artisan vendor:publish --tag=concierge-migrations` (or let the package run them), then `php artisan migrate`. Update anything of your own that names the old tables: raw SQL, RLS policies or `except` lists, `exists:`/`unique:` validation rules, and a subclassed model's `$table`. If you already have a table under one of the new names, the migration stops and says which; rename yours first.

## \[0.11.2\] - 2026-11-15

### Changed

- **tey/mod 0.12, 0.13 and 0.14 are allowed.** The tey/mod constraint now ends `|| ^0.11 || ^0.12 || ^0.13 || ^0.14`, so an app can take mod 0.14 and its automatic dev discovery cache. No Concierge code changed.

## \[0.11.1\] - 2026-11-08

- **Members index host scope is back.** `MembersIndex::scopeMembersUsing()` shipped in 0.9.3 from the 0.9.x branch but never reached 0.10.0 or 0.11.0. Pass `scopeMembersUsing(fn (Builder $memberships, Workspace $workspace) => …)` to narrow who the members index lists, for example to hide a support role. It applies to the Members tab's rows and its count alike, and an `orWhere` in it can't widen the workspace's own constraints. It also covers a single member: `MembersIndex::row()` treats a member it hides as not found (`ModelNotFoundException`, a 404), and the new `MemberPage::scopeMembersUsing()` takes the same scope for the member page. (#159)

### Changed

- **Setup is decided at boot.** Concierge now decides whether it is set up when it boots, not when it registers. A package that sets `concierge.setup` to `true` from its own `register()` now turns Concierge on, and the feature switches it merges count too. Apps with `config/concierge.php`, and apps with neither the file nor the switch, behave as before. An app's own bindings for Concierge's services, made at register, still win. Concierge's services are now bound at boot, so a provider that uses them in its own boot before Concierge has booted won't find them. (#160)

## \[0.11.0\] - 2026-11-08

### Changed

- A suspended member's row in `MembersIndex` offers only Reinstate, plus Remove. Their other actions come back once they are reinstated (#157).

### Upgrading

- Change role is no longer offered for non-Active members, and the server now refuses it: `ChangeMemberRoles` denies a suspended member with `not_active` (a 403 through the routes). Reinstate the member first.

## \[0.9.3\] - 2026-10-30

### Added

- **`MembersIndex::scopeMembersUsing($scope)`**: a host narrows the members the index lists and counts with its own rule (a `function (Builder $memberships, Workspace $workspace): void`). It's applied to both the rows and the Members tab count, inside a nested `where`, so the host's `orWhere` can't widen the workspace, guest or status constraints. Without a scope, the index behaves as before.

## \[0.10.0\] - 2026-10-29

### Added

- **`php artisan concierge:install`** detects the app, asks only what it can't detect, and sets concierge up, printing one line per step (#144).
  
  - It detects the starter kit (Vue, React, Svelte, Livewire or none), WorkOS AuthKit, the sign-in, the user model, any team or organisation model, and Spatie's setup.
  - It asks whether to adopt a team model, which mode to use, and whether to turn on local login, each with a flag; `--no-interaction` takes the defaults.
  - It publishes and configures Spatie permission, writes `config/concierge.php`, migrates and syncs roles.
  - It never rewrites models: one missing a contract gets the exact lines to add, and the command stops until you run it again.
  - Running it again changes nothing that's already in place. `--dry-run --json` gives the plan.
  
- **Default routes, controllers and policies**, each overridable (#145). Named `concierge.*` routes cover managing members (index, invite, member page, roles, suspend, reinstate, remove, transfer ownership, invitation resend and revoke) and accepting invitations.
  
  - They're registered only when concierge is set up, membership is on and `concierge.routes.enabled` is true. `concierge:install` writes `'enabled' => true`; the package default is `false`.
  - Override pieces through config (`routes.prefix`, `routes.middleware`, `routes.invitation_middleware`, `routes.home`, `routes.pages`), by binding a controller subclass, or through Gate abilities (`Tey\Concierge\Http\Abilities`). An app's own ability definition always wins.
  - Pages render through the new `Contracts\PageResponder`: Inertia when installed, JSON otherwise.
  - There are new page-prop builders (`MemberPage`, `InviteMemberPage`, `AcceptInvitationPage`, `RoleOptions`), plus `MembersIndex::row()` and `roleBadges()`.
  - With the routes on, `Concierge::invitationUrl()` defaults to `concierge.invitations.show`; `invitationUrlUsing()` still wins.
  
- **Laravel Boost guidance** (#146): a guideline and a `concierge-development` skill, so coding agents use concierge's actions and routes instead of rebuilding them. A test fails if a command, option, action or event ships without being named in the skill.
  
- **Read-only Boost MCP tools** `concierge-status` and `concierge-plan` (#147). They're added to Boost's MCP server when Boost is installed, and they work before setup. Inviting, granting roles and creating owners stay with `php artisan concierge:*`.
  

### Changed

- **Concierge registers nothing until it's set up** (#142). Without the app's own `config/concierge.php` (or with `'setup' => false`), it registers no migrations, routes, middleware, listeners, bindings or commands other than `concierge:install`. So `composer require tey/concierge` followed by `php artisan migrate` creates no concierge tables. `php artisan about` shows the setup state.

### Fixed

- The scaffolding tests are safe under `pest --parallel`: each test process gets its own copy of the Testbench skeleton (#148).

### Upgrading

- **Existing apps: nothing changes.** Your `config/concierge.php` marks concierge as set up, so it registers exactly as before. Without a `routes` key, the new routes stay off, no Gate abilities are defined, and invitation links still come only from `invitationUrlUsing()`.
- **To adopt the default routes**, copy the `routes` block from the package config into `config/concierge.php` with `'enabled' => true`, run `php artisan concierge:pages` if you haven't, and remove your own routes and controllers for the same pages. Check that `routes.prefix` doesn't clash with your paths; the default is no prefix, giving `/members` and `/invitations/{token}`. Add rate limiting through `routes.invitation_middleware` (for example `throttle:30,1`).
- **With Laravel Boost**, run `php artisan boost:install` or `boost:update` to pick up the guidance and tools.
- Running `concierge:install` on an app that's already set up is safe: it reports what's in place and changes nothing.

## \[0.9.2\] - 2026-10-29

### Fixed

- **A comma in the members or invitations search no longer returns a 500.** `MembersIndex` registered its `search` and `role` filters with Spatie's default `,` delimiter and then cast the value with `(string)`, so `?filter[search]=Viewer, Owner` hit "Array to string conversion". Search and role now take one value (no delimiter). An array value (`filter[search][]=x`, `sort[]=x`, `tab[]=x`) is ignored as invalid input, or for `tab` refused as an unknown tab, and never cast to a string. This matches tey/kit 0.5.21's TableQuery fix.

## \[0.9.1\] - 2026-10-29

### Changed

- The current workspace and a user's memberships are read once per request and remembered in a request-scoped `RequestMemo` (bound with `scoped()`, so it's dropped between requests, queued jobs and Octane requests; no cache store). It's cleared by writes to the membership, ownership, workspace, user and role tables, by a transaction rollback, and when the workspace context is entered or left. For 5 repeated calls in one request: `member()` 20 → 4 queries, `workspacesOf()` 25 → 5, `current()` 5 → 1 (#141, closes #128).

### Known limitations

- A host that writes those tables over another database connection, or with query events off, sees the remembered reads until the request ends.

## \[0.9.0\] - 2026-10-28

### Added

- **Scoped invitations:** invite someone to act on one record with no other access in the workspace. An invitation takes an optional `scope` (a morph type and id, part of its fingerprint). Accepting it creates a guest-only membership plus a `concierge_membership_scopes` row (invited_by, accepted_at, revoked_at). A full member given a scope stays a full member and gains the scope (#138, closes issue 133).
- `ScopedAccess` contract with a membership-backed implementation, a `concierge.scoped:{param}[,members]` middleware, and facade helpers, for routes, policies and MCP tools to share one access check.
- `RevokeScope`: immediate. It kills a pending link, and removes the guest membership when it was the last scope; the account survives. `ScopeAccepted` and `ScopeRevoked` events.
- Guest exclusions by default: scoped guests are left out of member lists, role pickers, role changes, ownership transfer and `concierge.member` (a guest-only membership gets 403).

### Changed

- Accepting a scoped invitation whose record was deleted refuses with `scope_missing`, writes nothing and leaves the invitation pending. A swapped record is refused as `GrantsChanged` through the fingerprint.

### Upgrading

- Run the new migration (`update_concierge_invitations_with_scope`). App mode refuses a scope.

### Known limitations

- No invite UI, `concierge:invite` option or TypeScript types for scopes yet; those follow.

## \[0.8.4\] - 2026-10-28

### Added

- `WorkspaceContext::enter($workspace, $refresh)` and `leave()`, an explicit enter/leave alongside the scoped `run()`. Entries nest, and `leave()` with nothing entered throws `LogicException`. `run()` is now enter, try, finally leave, with unchanged behaviour. This lets a tenant switch task (spatie/laravel-multitenancy) hold the workspace context across a job or command (#136).

### Upgrading

- An app with its own `WorkspaceContext` implementation must add `enter()` and `leave()`.

## \[0.8.3\] - 2026-10-28

### Fixed

- An invited sign-up through Fortify's registration is created with its email verified when a remembered pending invitation (member or tenant) matches the address, so the invitee gets one email, not a second verification email.
- Accepting an invitation as a signed-in, unverified account whose email is the invited address verifies it inside the accept transaction (member, app-wide and tenant invitations) and reports it Ready. A different address is still Unverified.
- A successful password reset through the emailed signed link verifies the account, since it proves control of the mailbox. This covers the first owner created by `concierge:owners`. See README, Security (#134).

## \[0.8.2\] - 2026-10-25

### Changed

- Allows `tey/mod` 0.11, which adds removing and moving generated files on update and fixes discovery stopping production boots without dev dependencies (#130).

## \[0.8.1\] - 2026-10-21

### Added

- **Join as the signed-in account.** A new `concierge.invitations.match_email` setting (default `true`, today's behaviour). When it's `false`, someone signed in with a different, verified email can accept an invitation as themselves. Every other check still applies: expiry, revoked, the workspace accepting members, the inviter still authorised, grants unchanged, and already a member. The invitation records who accepted it and whether they used a different email (#127).
- The accept page offers "Join as {email}" before Switch account, with "This invitation was sent to {email}." Member rows in `MembersIndex` carry `acceptedWithOtherEmail` and `invitedEmail`, so a host can show who accepted.
- `docs/scenarios.md` adds the join-as cases and updates the accept decision tree.

### Upgrade notes

- Publish and run the new migration (`update_concierge_invitations_with_acceptor`). It adds one boolean column, defaulting to false.
- Nothing else changes unless you set `concierge.invitations.match_email` to `false`. To offer Join as, pass `otherEmail: $inspection->otherEmail`, `signedInAs` and the `switchAccount` link on the ready state.

## \[0.8.0\] - 2026-10-21

### Added

- **Switch account on invitations.** Someone signed in as a different email who opens an invitation sees who it is for, with Switch account and Cancel. Switching keeps a signed, short-lived invitation token through sign-out and sign-in (or registration) and returns them to accept it. A signed-out person with an existing account signs in and comes straight back to accept.
- **No-workspace landing.** A member who is removed, leaves or is suspended is moved to their next active workspace, or to none, and sent to `workspaces.no_workspace_url` instead of an error.
- `CopyInvitationLink` issues a new invitation link without sending an email, and the previous link stops working. `MembersIndex` offers it as a `copy_link` row action to people who may resend, with the confirmation "The previous link will stop working."
- Invitations take an optional personal `message` (up to 500 characters), set by `InviteMember` and `ResendInvitation`. It's shown on the invitation, on member-list rows and in the invitation email.
- Suspend and reinstate row actions ask for confirmation.
- `docs/scenarios.md`: every membership and invitation scenario with the test that proves it, plus diagrams of accepting an invitation, the membership lifecycle and where a member lands after signing in.

### Fixed

- Searching members and invitations ignores case on every database. It was case-sensitive on PostgreSQL.

### Upgrade notes

- Publish and run the new migration (`update_concierge_invitations_with_message`).
- Member-only workspace routes now return 404 to someone who was never a member (it was 403). A past member is redirected to `workspaces.no_workspace_url` instead.
- The `accept.wrong_account` label has new wording. `accept.wrong_account_as`, `accept.switchAccount` and `accept.cancel` are new labels.
- `MembersIndex` rows include a `copy_link` action when the host maps `invitation.copyLink`.

## \[0.7.6\] - 2026-10-20

### Fixed

- Allow `tey/mod` `^0.8`, `^0.9` and `^0.10` again. v0.7.5 narrowed the constraint back to `^0.6.1 || ^0.7` because the widening shipped in v0.7.4 had not reached `main`, so apps on `tey/mod` 0.8 to 0.10 could not install it (#125).

### Changed

- Bump the development dependency `vite` to `^8.3.4` (#124).

### Upgrade notes

- None. v0.7.6 is v0.7.5 with the `tey/mod` constraint of v0.7.4. Apps on v0.7.5 can update directly, and apps on v0.7.4 get everything in v0.7.5 (`LeaveWorkspace`, `MembersIndex`).

## \[0.7.5\] - 2026-10-20

### Added

- `LeaveWorkspace::run($user, $workspace)` lets a member end their own membership of one workspace. It takes the same locks as the other membership actions, clears the member's roles and permissions in that workspace only, and dispatches `MembershipRemoved` with the member as the actor. The owner is refused with `owner_must_transfer` until ownership is transferred (#122).
  
- `MembersIndex` builds the whole members page for a workspace, so an app or a UI kit renders it and carries no membership logic of its own (#123):
  
  - Members and Invitations tabs (`?tab`), each with its label, URL and a server-side count that follows the active search.
  - Sort, search, role and status filters and pagination through spatie/laravel-query-builder. An unknown sort, filter or tab is a 400, and `per_page` is capped at 100.
  - Each row carries only the actions the grant rules let the viewer take, decided by rank. Destructive actions carry their confirmation words, and nothing is shown disabled.
  - `table` gives the active tab's rows in the shape a generic data table takes, with a `first-use` or `no-results` empty state decided on the server.
  
- `MembersPage.vue` shows the tabs on Concierge's own primitives, through a new `ui/Tabs.vue` (#123).
  

### Changed

- Require `spatie/laravel-query-builder` `^7.3`.

### Upgrade notes

- No migration and no config key.
- TypeScript hosts that build `MemberRow`, `InvitationRow` or `MembersPageProps` by hand (fixtures, mocks) now need `actions: []`, and `tab`, `tabs` and `table` on the page props. Props built by PHP are unaffected.
- `LeaveWorkspace` and `MembersIndex` are workspace mode only. In app-wide mode they throw `UnsupportedConfiguration`.

## v0.7.4 - 2026-10-19

### Added

- `concierge:owners` creates the owners listed in `CONCIERGE_OWNERS` and sends each new one a set-password link. It is safe to run on every deploy, and takes `--workspace`, `--dry-run` and `--json` (#94).

### Changed

- Allow `tey/mod` `^0.10` alongside `^0.6.1`, `^0.7`, `^0.8` and `^0.9`.


---

**Full Changelog**: https://github.com/teylabs/concierge/compare/v0.7.3...v0.7.4

## v0.7.3 - 2026-10-19

### Changed

- Allow `tey/mod` `^0.9` alongside `^0.6.1`, `^0.7` and `^0.8`, so apps on mod 0.9 can install concierge.


---

**Full Changelog**: https://github.com/teylabs/concierge/compare/v0.7.2...v0.7.3

## v0.7.2 - 2026-10-19

### Changed

- Allow `tey/mod` `^0.8` alongside `^0.6.1` and `^0.7`, so apps on mod 0.8 can install concierge.


---

**Full Changelog**: https://github.com/teylabs/concierge/compare/v0.7.1...v0.7.2

## v0.7.1 - 2026-10-13

### Changed

- Allow `tey/mod` `^0.7` alongside `^0.6.1`, so apps on mod 0.7 can install concierge (#110).


---

**Full Changelog**: https://github.com/teylabs/concierge/compare/v0.7.0...v0.7.1

## \[0.7.0\] - 2026-10-11

Concierge is now built on [mod](https://mod.teylabs.com): one command wires its pages into your app. This release also brings early, opt-in parts of 0.8. An app that leaves the new `mode` key unset behaves exactly as on 0.6.

### Upgrading

- **A new `concierge_accounts` table arrives with `php artisan migrate`.** If you published concierge's migrations into your app, copy the new `create_concierge_user_accounts_table` migration from the package's `database/migrations` alongside them.
- **Workspace apps should declare their mode.** Add `'mode' => 'workspaces'` to `config/concierge.php`. Until 1.0, concierge infers it from `models.workspace`, and `php artisan about` shows a deprecation line until you add the key.

### Added

- Concierge declares its Inertia pages and frontend wiring to mod: the `@tey/concierge` alias, its TypeScript paths and its Tailwind source.
  
  - `php artisan mod:install inertia --dry-run` shows the edits, and `mod:install inertia` applies them. That replaces the hand-written alias, paths and source.
  - It works whether concierge is installed from Packagist or symlinked from a path repository.
  - You still import `concierge.css` yourself, until #81. (#17, #70, #76)
  
- `php artisan concierge:pages` writes concierge's Inertia wrapper pages into your own `resources/js/pages/Concierge`, placed by your app's mod layout. A React app is told which `.tsx` stubs to supply. (#62)
  
- App-wide mode, early and opt-in (`'mode' => 'app'`).
  
  - Invitations and roles apply to the whole app, with no workspace model, through `EstablishOwner`, `InviteUser`, `ChangeUserRoles` and `RemoveUser`.
  - The last owner can never be removed, demoted or deleted.
  - App-wide invitations can't be resent or revoked yet (#79).
  - It completes in 0.8. (#19, #65, #69)
  
- Starter kit teams, early and opt-in (`'workspaces' => ['engine' => 'kit']`).
  
  - Concierge reads a kit's teams, members and roles through an adapter and never writes the kit's tables.
  - `php artisan concierge:import-members` copies an existing pivot into concierge's own engine.
  - Protect kit routes with the kit's `EnsureTeamMembership` for now (#80). (#20, #68)
  
- The Users pages for app-wide mode, early: `UsersPage`, `UserPage` and `InviteUserPage`.
  
  - They have search, role and status filters, plus `Concierge::userColumns()` for your own columns.
  - `UpdateUser` edits a user's name and email.
  - Your controllers supply the props and links until concierge ships routes (#28). (#43, #75, #77)
  
- Deactivation, early.
  
  - `DeactivateUser` and `RestoreUser` take a user's access away and give it back, keeping their roles and history.
  - A deactivated user is refused at sign-in.
  - The `concierge.active` middleware signs out existing sessions and refuses API tokens without deleting them. (#44, #74)
  

### Changed

- Concierge requires `tey/mod` ^0.6.1. Mod lists the pages recipe as `mod:concierge/pages` (it was `mod:concierge-pages`); `php artisan concierge:pages` is unchanged. (#70, #76)
- `AcceptInvitationMetadata` gains an optional `appName`, so existing code keeps working (#75).

## \[0.6.0\] - 2026-10-11

Registration gating, an admin-forced password reset and initials avatars, and two fewer dependencies.

### Upgrading

- **Concierge no longer requires `lorisleiva/laravel-actions` or `spatie/laravel-data`.** If your app uses either one itself and only had it because concierge required it, add it to your own `composer.json` before updating.
- **Page props are `readonly` classes.** Code that changed a prop object after building it, or that extended one as a non-readonly class, needs to change. Building and passing them as documented is unaffected.

### Added

- Registration gating. `CONCIERGE_REGISTRATION` is `open` (the default), `domains`, `invitation` or `closed`, with `CONCIERGE_REGISTRATION_DOMAINS` for `domains` mode.
  
  - In `invitation` and `domains` modes, someone holding a valid invitation can register with the email it was sent to.
  - It fails closed: an unknown or empty mode counts as `closed`, and so does `domains` mode with no domains.
  - It works with Fortify with no app code. Otherwise, add the `MayRegister` rule to the email field. (#45)
  
- `ForcePasswordReset::run($actor, $membership, resetTwoFactor: false)`.
  
  - It replaces the password with an unknown one, cycles the remember token, and ends the user's database sessions. It then sends a reset link through the user's own reset notification.
  - The same rules as suspending a member apply, and a new `AccountGuard` contract can veto it.
  - It fires `PasswordResetForced`. (#47)
  
- Initials avatars. `UserSummary` carries an `avatar`: a photo URL when the app has one (`Concierge::avatarUsing(...)`), and otherwise initials and a stable colour, with no outside requests. The Vue kit exports an `Avatar` component. (#48)
  

### Changed

- Actions are plain classes, and every documented `::run(...)` call still works. Page props are plain `readonly` classes with unchanged output. The generated `types.ts` is byte-identical apart from the avatar fields. (#51)

## \[0.5.0\] - 2026-10-11

Concierge is public, installs with `composer require tey/concierge`, and is documented at https://concierge.teylabs.com. Apps that added this GitHub repository to Composer can remove that `repositories` entry.

### Added

- A new README and a documentation site, including configuration and actions-and-events reference pages (#59, #10, #11, #12, #14).

### Changed

- Local login is tested across the full environment matrix: caches, every source of `APP_ENV`, exact values, php-fpm, `php artisan serve` and long-lived workers. Its behaviour is unchanged from 0.4.1 (#53, #9).
- `composer lint` runs Pint in test mode (#56).
- A development-only build dependency is updated: source-map-js 1.2.2 (#54).

## \[0.4.1\] - 2026-10-04

### Security

- Local login fails closed when a cached configuration disagrees with the running process. A configuration cache built under `APP_ENV=local` and served by a production process could previously offer and accept passwordless local login. Local login now requires both Laravel's environment and the process's own `APP_ENV` to be exactly `local`, and a missing value fails closed. Route registration, the login offer and a request-time check all use the same rule. A cached local development boot must supply `APP_ENV=local` through the runtime environment (#6, #7).

## \[0.4.0\] - 2026-10-04

### Upgrading

- **Re-inviting an email that already has a tenant workspace is refused by default,** with "That email already has a workspace." Set `tenant_invitations.allow_reinvite_after_accept = true` to keep 0.3's behaviour, which gives them a second workspace.

### Changed

- Re-inviting an email that already has a tenant workspace is refused unless `allow_reinvite_after_accept` is on (#4).
- The README covers a `Gate::before` that returns true: it also grants `concierge.manage-tenants`, and the README gives an opt-out snippet (#4).

### Fixed

- Resending a tenant invitation keeps the original `inviter_id`. The resender is the event's `actorId` (#4).

## \[0.3.0\] - 2026-10-03

### Added

- Optional tenant invitations, off by default (`concierge.features.tenant_invitations`). A platform owner invites an email, and accepting gives the invitee their own new workspace, which they own. With the flag off, no table, rate limiter or Gate ability is registered.
  - The actions are `InviteTenant`, `ResendTenantInvitation` (which rotates the token), `RevokeTenantInvitation`, `InspectTenantInvitation` and `AcceptTenantInvitation`.
  - Accepting needs the invited, verified email. Your app provisions the workspace through `Concierge::provisionWorkspaceUsing()`, in the same transaction.
  - Platform owners come from the `concierge.tenant_invitations.platform_owners` email list or a Gate ability, and the check fails closed.
  - Delivery isn't tenant-aware: apps on spatie/laravel-multitenancy list `DeliverTenantInvitation` in `not_tenant_aware_jobs`.
  

## \[0.2.0\] - 2026-10-02

### Added

- Optional one-click local login: sign in as the account in your configuration in the `local` environment. The account is created once, with a randomized password, and existing accounts are kept. Every request checks the environment and configuration, including with cached routes.
- An optional Vue `LocalLoginButton`.
- Membership can be switched off for apps that only need local login.
