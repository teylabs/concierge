<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Concierge\Tenancy\Rls;

/**
 * From 0.18: with row-level security on, the tables in concierge.tenancy.rls.tenant_tables (Spatie's `media` and `activity_log` by default) are
 * stamped (Rls::stamp()): each row takes the workspace of the transaction that writes it, and the policy keeps it there. The user model's rows,
 * and rows with no type, stay shared unless the table's entry lists its own `shared` types. A table that does not exist yet is skipped; once it
 * does, concierge:rls:check fails until a migration stamps it. With RLS off nothing changes, so a kit app's tables are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! config('concierge.tenancy.rls.enabled', false)) {
            return;
        }
        foreach ($this->tables() as $table => $options) {
            if (Schema::hasTable($table)) {
                Rls::stamp($table, $options['shared'], $options['type_column']);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->tables()) as $table) {
            if (Schema::hasTable($table)) {
                Rls::unstamp($table);
            }
        }
    }

    /** @return array<string, array{type_column: string, shared: list<string|null>}> */
    private function tables(): array
    {
        $user = ConciergeModels::user();
        $tables = [];
        foreach (Rls::tenantTables() as $table => $options) {
            $tables[(string) $table] = [
                'type_column' => (string) ($options['type_column'] ?? 'model_type'),
                'shared' => $options['shared'] ?? [null, (new $user)->getMorphClass()],
            ];
        }

        return $tables;
    }
};
