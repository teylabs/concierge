# Working on concierge

concierge (`tey/concierge`) is a Laravel package (PHP 8.4+, Laravel 13) for users, roles and workspaces. It builds on spatie/laravel-permission and tey/mod, with optional Inertia + Vue pages. Read `README.md`, `ROADMAP.md`, the docs at https://concierge.teylabs.com and the issue you're working on before changing code.

## Gates

Run these before pushing to `main` or opening a pull request:

- `composer test`: the full Pest suite on SQLite.
- `composer analyse`: PHPStan.
- `composer lint`: Pint (`composer format` fixes style).

When you touch `resources/js`, `src/Data/UI` or the harness, also run:

- `vendor/bin/pest tests/Data/UI`, then `npm run types:generate` if the generated `types.ts` is out of date;
- `npm run types:check` and `npm run format:check`;
- `npm run test:browser` (Playwright, desktop and phone).

CI also runs the suite on PostgreSQL 18 and a clean consumer install (`npm run consumer:proof`). Every check must be green before a release is tagged.

## Conventions

- Follow the surrounding code: naming, structure, comment density. Concierge is glue: it reuses Laravel, Spatie and mod rather than reinventing them.
- Styling is pure Tailwind: utilities in the markup (arbitrary values, variants such as `dark:`, `backdrop:` and `@container`) and tokens through `@theme` or the `--concierge-*` variables. No hand-written CSS rules, `<style>` blocks or inline `style=` for appearance.
- If Tailwind genuinely can't express something, say why in the commit message and add the file to the allow-list in `tests/StylingTest.php` with a one-line reason.
- Every change gets tests that fail without it. Test both modes where it matters: app-wide (`tests/AppMode`) and workspaces, with Spatie teams on and off.
- Migrations in `database/migrations` are published into apps: never change one that has been released; add a new one. The one exception is a migration that fails to run on a supported database, and only with a change that is a no-op where it already ran.
- Don't edit `CHANGELOG.md`; it's written from the release notes. Put upgrade notes in the PR body, or in the release notes when shipping to `main`.
- Update the README when a documented command, option or default changes.
- Prose uses Canadian spelling ("behaviour", "colour"; "-ize" is fine): plain, short sentences, no marketing.

## Git and shipping

- Commit as `Jasper Tey <jasper@teylabs.com>`, with imperative, sentence-case subjects (e.g. "Add app-wide user deactivation").
- **No attribution of any kind:** no `Co-authored-by`, no agent thread IDs, no "Generated with" lines, no links to agent sessions, in commits, PR titles, PR bodies or release notes.
- Contributors and helper agents work on a branch from the latest `origin/main` and open **draft** pull requests. Title them like a commit subject; the body says what changed, how it was verified, and `Closes #N`. Never merge, push to `main`, tag or release.
- The project's designated lead agent maintains the package and ships straight to `main`: commit, rebase onto `origin/main`, run the gates, push, then fix forward or revert at once if CI on `main` goes red. A change to sign-in or auth, migrations, or RLS and tenancy first gets a clean review from a separate agent on the exact commit. The lead tags releases once every check is green.
- This is a public repository: never include secrets, local absolute paths, private app names or internal notes.
