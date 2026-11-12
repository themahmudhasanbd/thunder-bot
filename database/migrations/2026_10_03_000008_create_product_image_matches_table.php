<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_image_matches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id');
            $table->uuid('conversation_id');
            $table->string('image_path');
            $table->string('image_url')->nullable();
            $table->string('status', 20)->default('pending');
            $table->json('matched_product')->nullable();
            $table->text('vision_description')->nullable();
            $table->decimal('confidence', 5, 2)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'status']);
            $table->index('conversation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_image_matches');
    }
};
