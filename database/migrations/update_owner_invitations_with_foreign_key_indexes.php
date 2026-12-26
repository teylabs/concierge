<?php

use Illuminate\Database\Migrations\Migration;
use Tey\Concierge\Support\ForeignKeyIndexes;

/**
 * From 0.20.6: an index for each foreign key on owner_invitations. Registered with the tenant invitations feature, so an app that
 * turns it on later gets them after the table.
 * See ForeignKeyIndexes::add() for what is skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        ForeignKeyIndexes::add([
            'owner_invitations' => ['workspace_id', 'inviter_id', 'accepted_by_id', 'revoked_by_id'],
        ]);
    }

    /** Nothing: up() is safe to run again, and an index of the same name may be the starter kit's. */
    public function down(): void {}
};
