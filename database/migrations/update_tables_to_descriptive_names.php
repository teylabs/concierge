<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * From 0.20: four tables take names that say what they hold, so an app's own
 * memberships or invitations never collide with them. Each table present under
 * its old name with Concierge's columns is renamed, rows, keys and foreign keys
 * intact (membership_scopes and the others follow their renamed tables); an
 * app's own table under an old name is left alone. It refuses before renaming
 * anything when a new name is already taken, so an app's own table is never
 * overwritten. A fresh install creates the old names first, then renames them here.
 * Unpublished migrations run in file-name order, so this name sorts after every
 * migration that writes the old names.
 */
return new class extends Migration
{
    private const RENAMES = [
        'memberships' => 'workspace_memberships',
        'ownerships' => 'workspace_ownerships',
        'invitations' => 'member_invitations',
        'account_statuses' => 'user_statuses',
    ];

    /** Columns only Concierge's table has, so an app's own table under an old name is never taken for it. */
    private const COLUMNS = [
        'memberships' => ['workspace_id', 'user_id', 'suspended_by_id', 'suspension_reason'],
        'ownerships' => ['workspace_id', 'membership_id', 'previous_membership_id', 'transferred_at'],
        'invitations' => ['token_hash', 'grants_fingerprint', 'pending_key', 'generation'],
        'account_statuses' => ['user_id', 'deactivated_by_id', 'deactivation_reason'],
    ];

    public function up(): void
    {
        $renames = array_filter(self::RENAMES, fn (string $to, string $from): bool => Schema::hasTable($from) && Schema::hasColumns($from, self::COLUMNS[$from]), ARRAY_FILTER_USE_BOTH);
        foreach ($renames as $from => $to) {
            if (Schema::hasTable($to)) {
                throw new RuntimeException('The table '.$to.' already exists, so '.$from.' cannot be renamed to it. Rename or drop the app\'s '.$to.' table, then migrate again.');
            }
        }
        foreach ($renames as $from => $to) {
            Schema::rename($from, $to);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::RENAMES, true) as $from => $to) {
            if (Schema::hasTable($to) && ! Schema::hasTable($from)) {
                Schema::rename($to, $from);
            }
        }
    }
};
