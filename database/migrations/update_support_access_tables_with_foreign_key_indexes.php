<?php

use Illuminate\Database\Migrations\Migration;
use Tey\Concierge\Support\ForeignKeyIndexes;

/**
 * From 0.20.6: an index for each foreign key on the support access tables. Registered with the support access feature, so an app that
 * turns it on later gets them after the tables.
 * See ForeignKeyIndexes::add() for what is skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        ForeignKeyIndexes::add([
            'support_grants' => ['user_id', 'revoked_by_id'],
            'support_sessions' => ['workspace_id', 'user_id', 'operator_id'],
        ]);
    }

    /** Nothing: up() is safe to run again, and an index of the same name may be the starter kit's. */
    public function down(): void {}
};
