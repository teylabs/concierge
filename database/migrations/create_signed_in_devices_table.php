<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tey\Concierge\Exceptions\UnsupportedConfiguration;
use Tey\Concierge\Support\ConciergeModels;

/**
 * From 0.16: one row per signed-in session, the person's own (never a workspace's), for concierge.devices. The session id is encrypted and found
 * by its HMAC; the user agent is kept only as its browser and platform, the IP only as its /24 or /48 (SignedInDevices). The schema is the kit's,
 * so a kit app that already has the table keeps it and its rows. Any other table of that name is never taken over.
 */
return new class extends Migration
{
    private const array COLUMNS = ['id', 'user_id', 'session_hash', 'session_id', 'browser', 'platform', 'ip_prefix', 'country', 'remembered', 'created_at', 'last_seen_at'];

    public function up(): void
    {
        if (Schema::hasTable('signed_in_devices')) {
            if (array_diff(self::COLUMNS, Schema::getColumnListing('signed_in_devices')) === []) {
                return;
            }

            throw new UnsupportedConfiguration('A signed_in_devices table already exists without the columns concierge.devices needs, so Concierge will not take it over. Rename the app\'s table, then run php artisan migrate again.');
        }

        $users = ConciergeModels::userTable();

        Schema::create('signed_in_devices', function (Blueprint $table) use ($users) {
            $table->id();
            // Null once signed out: the row is retired, keeping only its HMAC until that session would have expired.
            $table->foreignId('user_id')->nullable()->constrained($users)->cascadeOnDelete();
            $table->char('session_hash', 64)->unique();
            $table->text('session_id')->nullable();
            $table->string('browser', 40)->nullable();
            $table->string('platform', 40)->nullable();
            $table->string('ip_prefix', 45)->nullable();
            $table->char('country', 2)->nullable();
            $table->boolean('remembered')->default(false);
            $table->timestamp('created_at');
            $table->timestamp('last_seen_at');
            $table->index(['user_id', 'last_seen_at']);
            $table->index('last_seen_at');
        });
    }

    public function down(): void
    {
        // A kit app's table is the kit's migration's to drop.
        if (in_array('2026_11_14_000507_create_signed_in_devices_table', app('migration.repository')->getRan(), true)) {
            return;
        }

        Schema::dropIfExists('signed_in_devices');
    }
};
