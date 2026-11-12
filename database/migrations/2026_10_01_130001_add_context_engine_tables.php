<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Proactive customer memory (AvA-inspired): durable facts extracted
        // from chat, recalled on every reply. No embeddings for MVP.
        Schema::create('customer_memories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->foreign('conversation_id')->references('id')->on('conversations')->cascadeOnDelete();
            $table->string('category'); // preference | order_info | language | contact | other
            $table->text('content');
            $table->timestamps();
            $table->index('conversation_id');
        });

        Schema::table('conversations', function (Blueprint $table) {
            // Rolling compact summary of older messages (layer c).
            $table->text('context_summary')->nullable();
            $table->unsignedInteger('context_summary_covered')->default(0);
            // Feedback hook: why a human took over + recent snapshot.
            $table->text('handoff_notes')->nullable();
        });

        Schema::table('product_sources', function (Blueprint $table) {
            // Per-store bot persona + FAQ/policies (layer a).
            $table->text('bot_persona')->nullable();
            $table->jsonb('knowledge_base')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_memories');

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['context_summary', 'context_summary_covered', 'handoff_notes']);
        });

        Schema::table('product_sources', function (Blueprint $table) {
            $table->dropColumn(['bot_persona', 'knowledge_base']);
        });
    }
};
