<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add composite B-tree indexes optimized for PostgreSQL 16, MySQL 8, and SQLite:
     * - (sandbox_token, server_timestamp, id): enables pure backward index scan for audit-log pagination
     * - (photo_purged_at, photo_expires_at): accelerates 10-minute ephemeral E2EE vault auto-purge
     */
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->index(['sandbox_token', 'server_timestamp', 'id'], 'attendances_sandbox_ts_id_idx');
            $table->index(['photo_purged_at', 'photo_expires_at'], 'attendances_vault_purge_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->dropIndex('attendances_sandbox_ts_id_idx');
            $table->dropIndex('attendances_vault_purge_idx');
        });
    }
};
