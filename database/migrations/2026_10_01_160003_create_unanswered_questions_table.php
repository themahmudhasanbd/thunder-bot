<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('unanswered_questions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id');
            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->uuid('conversation_id')->nullable();
            $table->foreign('conversation_id')->references('id')->on('conversations')->nullOnDelete();
            $table->text('question');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unanswered_questions');
    }
};
