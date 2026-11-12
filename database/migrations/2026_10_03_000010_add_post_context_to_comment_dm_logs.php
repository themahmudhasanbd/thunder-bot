<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comment_dm_logs', function (Blueprint $table) {
            $table->text('post_excerpt')->nullable();
            $table->string('product_name', 255)->nullable();
            $table->string('product_price', 64)->nullable();
            $table->boolean('ai_generated')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('comment_dm_logs', function (Blueprint $table) {
            $table->dropColumn(['post_excerpt', 'product_name', 'product_price', 'ai_generated']);
        });
    }
};
