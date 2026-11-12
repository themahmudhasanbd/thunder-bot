<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Chat "carts": product interest captured from the conversation.
        // A session becomes abandoned after 60 idle minutes with items but no
        // order, and the recovery job reminds the customer (max 2 reminders).
        Schema::create('cart_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->json('items')->nullable(); // [{id, name, price}]
            $table->string('customer_name', 120)->nullable();
            $table->string('customer_phone', 32)->nullable();
            $table->string('status', 16)->default('active'); // active|abandoned|recovered|ordered
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->timestamp('recovered_at')->nullable();
            $table->unsignedTinyInteger('reminders_sent')->default(0);
            $table->timestamps();

            $table->unique('conversation_id');
            $table->index(['workspace_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_sessions');
    }
};
