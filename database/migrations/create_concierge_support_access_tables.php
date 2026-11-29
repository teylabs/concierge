<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tey\Concierge\Support\ConciergeModels;

/**
 * Support access (features.support_access): an owner's consent, one row per time
 * they allow it (support_grants), and one row per session someone ran under it
 * (support_sessions), kept after both end as the record of who signed in as whom.
 */
return new class extends Migration
{
    public function up(): void
    {
        $users = ConciergeModels::userTable();
        $workspaces = ConciergeModels::workspaceTable();

        Schema::create('support_grants', function (Blueprint $table) use ($users, $workspaces) {
            $table->id();
            $table->foreignId('workspace_id')->constrained($workspaces)->cascadeOnDelete();
            // The owner who allowed it, and the person a session signs in as.
            $table->foreignId('user_id')->constrained($users)->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_id')->nullable()->constrained($users)->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'expires_at']);
        });

        Schema::create('support_sessions', function (Blueprint $table) use ($users, $workspaces) {
            $table->id();
            $table->foreignId('support_grant_id')->constrained('support_grants')->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained($workspaces)->cascadeOnDelete();
            // Kept when the support person's account is deleted: the record outlives them.
            $table->foreignId('operator_id')->nullable()->constrained($users)->nullOnDelete();
            $table->foreignId('user_id')->constrained($users)->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 16)->nullable();
            $table->timestamps();

            $table->index(['support_grant_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_sessions');
        Schema::dropIfExists('support_grants');
    }
};
