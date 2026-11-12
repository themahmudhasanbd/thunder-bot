<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comment_dm_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id');
            $table->uuid('page_id');
            $table->string('comment_id', 128)->unique();
            $table->string('commenter_id', 64)->nullable();
            $table->string('commenter_name', 255)->nullable();
            $table->string('post_id', 128)->nullable();
            $table->string('matched_keyword', 128)->nullable();
            $table->boolean('message_sent')->default(false);
            $table->string('skip_reason', 64)->nullable();
            $table->timestamps();

            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->foreign('page_id')->references('id')->on('pages')->cascadeOnDelete();
            $table->index(['workspace_id', 'commenter_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_dm_logs');
    }
};
