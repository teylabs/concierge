<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$migration = fn (string $name) => require dirname(__DIR__, 2).'/database/migrations/'.$name.'.php';

it('ends a fresh install on the current table names', function () {
    foreach (['workspace_memberships', 'membership_scopes', 'workspace_ownerships', 'member_invitations', 'user_statuses', 'owner_invitations'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }
    foreach (['memberships', 'ownerships', 'invitations', 'account_statuses', 'concierge_memberships', 'concierge_membership_scopes', 'concierge_ownerships', 'concierge_invitations', 'concierge_accounts', 'concierge_tenant_invitations'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse($table);
    }
    expect(collect(Schema::getForeignKeys('membership_scopes'))->firstWhere('columns', ['membership_id'])['foreign_table'])->toBe('workspace_memberships')
        ->and(collect(Schema::getForeignKeys('membership_scopes'))->firstWhere('columns', ['invitation_id'])['foreign_table'])->toBe('member_invitations');
});

it('names every index within MySQL\'s and MariaDB\'s limit of 64 characters', function () {
    // Bites on SQLite, which keeps names whole; PostgreSQL truncates them to 63, so it passes there regardless.
    $tables = ['workspace_memberships', 'membership_scopes', 'workspace_ownerships', 'member_invitations', 'user_statuses', 'owner_invitations', 'signed_in_devices'];

    $tooLong = collect($tables)
        ->flatMap(fn (string $table) => collect(Schema::getIndexes($table))->pluck('name'))
        ->filter(fn (string $name) => strlen($name) > 64)
        ->values()
        ->all();

    expect($tooLong)->toBe([]);
});

it('moves an app upgrading from before 0.12 through both renames, rows intact', function () use ($migration) {
    $migration('update_tables_to_descriptive_names')->down();
    $migration('update_concierge_tables_to_plain_names')->down();
    $migration('update_concierge_tenant_invitations_to_owner_invitations')->down();
    expect(Schema::hasTable('concierge_memberships'))->toBeTrue();
    $user = DB::table('users')->insertGetId(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'x']);
    DB::table('concierge_accounts')->insert(['user_id' => $user, 'status' => 'active']);

    $migration('update_concierge_tables_to_plain_names')->up();
    $migration('update_concierge_tenant_invitations_to_owner_invitations')->up();
    $migration('update_tables_to_descriptive_names')->up();

    expect(DB::table('user_statuses')->where('user_id', $user)->value('status'))->toBe('active')
        ->and(Schema::hasTable('concierge_accounts'))->toBeFalse()
        ->and(Schema::hasTable('account_statuses'))->toBeFalse()
        ->and(Schema::hasTable('owner_invitations'))->toBeTrue();
});

it('moves an app on 0.12 to 0.19 to the new names, rows and foreign keys intact', function () use ($migration) {
    $migration('update_tables_to_descriptive_names')->down();
    expect(Schema::hasTable('memberships'))->toBeTrue();
    $user = DB::table('users')->insertGetId(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'x']);
    DB::table('account_statuses')->insert(['user_id' => $user, 'status' => 'deactivated']);

    $migration('update_tables_to_descriptive_names')->up();

    expect(DB::table('user_statuses')->where('user_id', $user)->value('status'))->toBe('deactivated')
        ->and(collect(Schema::getForeignKeys('workspace_ownerships'))->pluck('foreign_table')->unique()->sort()->values()->all())->toBe(['workspace_memberships', 'workspaces'])
        ->and(collect(Schema::getForeignKeys('user_statuses'))->firstWhere('columns', ['invitation_id'])['foreign_table'])->toBe('member_invitations');
});

it('refuses, renaming nothing, when a new name is already the app\'s', function () use ($migration) {
    $migration('update_tables_to_descriptive_names')->down();
    Schema::create('user_statuses', fn ($table) => $table->id());

    expect(fn () => $migration('update_tables_to_descriptive_names')->up())->toThrow(RuntimeException::class, 'The table user_statuses already exists, so account_statuses cannot be renamed to it');
    expect(Schema::hasTable('memberships'))->toBeTrue()
        ->and(Schema::hasTable('workspace_memberships'))->toBeFalse()
        ->and(Schema::hasTable('account_statuses'))->toBeTrue();
});

it('leaves an app\'s own table under an old name alone', function () use ($migration) {
    $migration('update_tables_to_descriptive_names')->down();
    Schema::rename('invitations', 'concierge_invitations_kept');
    Schema::create('invitations', fn ($table) => $table->id());
    Schema::table('invitations', fn ($table) => $table->string('email'));
    DB::table('invitations')->insert(['email' => 'app@example.test']);

    $migration('update_tables_to_descriptive_names')->up();

    expect(DB::table('invitations')->value('email'))->toBe('app@example.test')
        ->and(Schema::hasTable('member_invitations'))->toBeFalse()
        ->and(Schema::hasTable('workspace_memberships'))->toBeTrue()
        ->and(Schema::hasTable('user_statuses'))->toBeTrue();
});

it('refuses, renaming nothing, when a plain name is already the app\'s', function () use ($migration) {
    $migration('update_tables_to_descriptive_names')->down();
    $migration('update_concierge_tables_to_plain_names')->down();
    Schema::create('invitations', fn ($table) => $table->id());

    expect(fn () => $migration('update_concierge_tables_to_plain_names')->up())->toThrow(RuntimeException::class, 'The table invitations already exists');
    expect(Schema::hasTable('concierge_memberships'))->toBeTrue()
        ->and(Schema::hasTable('memberships'))->toBeFalse();
});

it('refuses to overwrite an app\'s owner_invitations table', function () use ($migration) {
    $migration('update_concierge_tenant_invitations_to_owner_invitations')->down();
    Schema::create('owner_invitations', fn ($table) => $table->id());

    expect(fn () => $migration('update_concierge_tenant_invitations_to_owner_invitations')->up())->toThrow(RuntimeException::class, 'The table owner_invitations already exists');
    expect(Schema::hasTable('concierge_tenant_invitations'))->toBeTrue();
});
