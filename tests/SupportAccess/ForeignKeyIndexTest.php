<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$migrations = fn () => array_map(
    fn (string $name) => require dirname(__DIR__, 2)."/database/migrations/{$name}.php",
    ['update_tables_with_foreign_key_indexes', 'update_owner_invitations_with_foreign_key_indexes', 'update_support_access_tables_with_foreign_key_indexes'],
);

/** Concierge's foreign keys that no index leads with. */
function unindexed_foreign_keys(): array
{
    $tables = ['workspace_memberships', 'membership_scopes', 'workspace_ownerships', 'member_invitations', 'user_statuses', 'owner_invitations', 'support_grants', 'support_sessions', 'signed_in_devices'];

    return collect($tables)->flatMap(function (string $table) {
        $leading = collect(Schema::getIndexes($table))->map(fn (array $index) => $index['columns'][0] ?? null)->all();

        return collect(Schema::getForeignKeys($table))
            ->map(fn (array $key) => $key['columns'][0])
            ->reject(fn (string $column) => in_array($column, $leading, true))
            ->map(fn (string $column) => "{$table}.{$column}");
    })->sort()->values()->all();
}

it('indexes every foreign key on a fresh install', function () {
    expect(Schema::hasTable('support_sessions'))->toBeTrue()
        ->and(Schema::hasTable('owner_invitations'))->toBeTrue()
        ->and(unindexed_foreign_keys())->toBe([]);
});

it('adds the indexes to an existing install, past an expression index and one the kit already added', function () use ($migrations) {
    // As an install made before these migrations has it.
    foreach (['member_invitations', 'membership_scopes', 'owner_invitations', 'support_grants', 'support_sessions', 'user_statuses', 'workspace_memberships', 'workspace_ownerships'] as $table) {
        foreach (collect(Schema::getIndexes($table))->pluck('name')->filter(fn (string $name) => str_starts_with($name, "{$table}_") && str_ends_with($name, '_id_index')) as $name) {
            Schema::table($table, fn ($blueprint) => $blueprint->dropIndex($name));
        }
    }
    expect(unindexed_foreign_keys())->toHaveCount(22);

    DB::statement('create index member_invitations_lower_email on member_invitations ((lower(email)))');
    Schema::table('support_grants', fn ($table) => $table->index(['user_id', 'expires_at'], 'kit_support_grants_user'));

    foreach ([...$migrations(), ...$migrations()] as $migration) {
        $migration->up();
    }

    expect(unindexed_foreign_keys())->toBe([])
        ->and(collect(Schema::getIndexes('support_grants'))->pluck('name')->all())
        ->toContain('kit_support_grants_user')
        ->not->toContain('support_grants_user_id_index');

    foreach ($migrations() as $migration) {
        $migration->down();
    }

    expect(unindexed_foreign_keys())->toBe([]);
});
