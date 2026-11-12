<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * users.id is a bigint (not UUID) — the original mcp_tool_calls
     * migration wrongly typed user_id as uuid, which broke audit writes.
     */
    public function up(): void
    {
        if (!Schema::hasTable('mcp_tool_calls')) {
            return;
        }

        // Postgres-only: the original migration typed user_id as uuid.
        // Fresh installs (and SQLite test DBs) already get the corrected
        // bigint type from the create migration, so there is nothing to do.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE mcp_tool_calls ALTER COLUMN user_id TYPE BIGINT USING (CASE WHEN user_id::text ~ '^[0-9]+$' THEN user_id::text::bigint ELSE NULL END)");
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('mcp_tool_calls')) {
            return;
        }

        DB::statement('ALTER TABLE mcp_tool_calls ALTER COLUMN user_id TYPE UUID USING user_id::text::uuid');
    }
};
