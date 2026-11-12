<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id');
            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->uuid('conversation_id')->nullable();
            $table->foreign('conversation_id')->references('id')->on('conversations')->nullOnDelete();
            $table->string('order_number')->unique();
            $table->string('customer_name');
            $table->string('customer_phone');
            $table->text('customer_address')->nullable();
            $table->json('items');
            $table->decimal('total', 10, 2);
            $table->string('currency', 10)->default('৳');
            $table->string('status')->default('pending');
            $table->string('source')->default('chat');
            $table->timestamps();
            $table->index(['workspace_id', 'status']);
            $table->index('customer_phone');
        });

        // Global order-number sequence (Postgres only; sqlite tests use a max()+1 fallback).
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE SEQUENCE IF NOT EXISTS order_number_seq START 1000');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP SEQUENCE IF EXISTS order_number_seq');
        }
    }
};
