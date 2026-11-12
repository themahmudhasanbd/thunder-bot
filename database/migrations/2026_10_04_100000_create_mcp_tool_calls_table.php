<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * API-access trail for MCP tool calls. Separate from billing_audit_logs
     * (the money trail): different retention, different audience.
     */
    public function up(): void
    {
        Schema::create('mcp_tool_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('token_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->uuid('workspace_id')->nullable()->index();
            $table->string('tool_name', 64)->index();
            $table->json('args_json')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('status', 16)->default('ok');
            $table->string('error_code', 64)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_tool_calls');
    }
};
