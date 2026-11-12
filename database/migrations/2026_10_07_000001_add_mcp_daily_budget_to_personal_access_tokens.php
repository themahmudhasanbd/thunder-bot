<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MCP Phase 2: per-token daily tool-call budget override.
 * Null = fall back to the platform `mcp_daily_budget_default` setting (1000).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedInteger('mcp_daily_budget')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropColumn('mcp_daily_budget');
        });
    }
};
