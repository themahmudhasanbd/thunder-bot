<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keyword triggers: instant canned replies (and/or drip enrollment)
        // when a customer message matches a keyword.
        Schema::create('keyword_triggers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id');
            $table->string('keyword', 120);
            $table->enum('match_type', ['contains', 'exact'])->default('contains');
            $table->text('response_text')->nullable();
            $table->uuid('drip_sequence_id')->nullable();
            $table->boolean('skip_ai')->default(true);
            $table->boolean('is_active')->default(true);
            $table->integer('priority')->default(0);
            $table->timestamps();

            $table->index('workspace_id');
            $table->unique(['workspace_id', 'keyword', 'match_type'], 'kw_trig_workspace_keyword_unique');
        });

        // Drip sequences: timed follow-up message series.
        Schema::create('drip_sequences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id');
            $table->string('name');
            $table->boolean('cancel_on_reply')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('workspace_id');
        });

        Schema::create('drip_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('drip_sequence_id');
            $table->unsignedInteger('step_order');
            $table->unsignedInteger('delay_minutes')->default(60);
            $table->text('message');
            $table->timestamps();

            $table->index('drip_sequence_id');
            $table->unique(['drip_sequence_id', 'step_order'], 'drip_steps_seq_order_unique');
        });

        Schema::create('drip_enrollments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('drip_sequence_id');
            $table->uuid('conversation_id');
            $table->unsignedInteger('current_step')->default(0);
            $table->enum('status', ['active', 'completed', 'cancelled'])->default('active');
            $table->timestamps();

            $table->index('drip_sequence_id');
            $table->index('conversation_id');
            $table->unique(['drip_sequence_id', 'conversation_id'], 'drip_enroll_seq_conv_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drip_enrollments');
        Schema::dropIfExists('drip_steps');
        Schema::dropIfExists('drip_sequences');
        Schema::dropIfExists('keyword_triggers');
    }
};
