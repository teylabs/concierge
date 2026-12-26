<?php

use Illuminate\Database\Migrations\Migration;
use Tey\Concierge\Support\ForeignKeyIndexes;

/**
 * From 0.20.6: an index for each foreign key on the membership tables that had none, so deleting a user or workspace and following an
 * invitation don't scan the table.
 * See ForeignKeyIndexes::add() for what is skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        ForeignKeyIndexes::add([
            'member_invitations' => ['inviter_id', 'accepted_by_id', 'accepted_membership_id', 'revoked_by_id'],
            'membership_scopes' => ['invitation_id', 'invited_by_id', 'revoked_by_id'],
            'user_statuses' => ['invitation_id', 'deactivated_by_id'],
            'workspace_memberships' => ['invitation_id', 'suspended_by_id', 'removed_by_id'],
            'workspace_ownerships' => ['previous_membership_id'],
        ]);
    }

    /** Nothing: up() is safe to run again, and an index of the same name may be the starter kit's. */
    public function down(): void {}
};
