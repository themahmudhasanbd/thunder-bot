<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-workspace courier credentials + defaults (one row per provider).
        Schema::create('courier_configs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id');
            $table->string('provider', 30); // steadfast|redx|pathao
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
            $table->text('credentials'); // encrypted JSON
            $table->json('settings')->nullable(); // pickup_store_id, default_weight_grams, note…
            $table->timestamps();

            $table->index('workspace_id');
            $table->unique(['workspace_id', 'provider'], 'courier_cfg_workspace_provider_unique');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('courier_provider', 30)->nullable()->after('status');
            $table->string('courier_tracking_id', 120)->nullable()->after('courier_provider');
            $table->string('courier_status', 60)->nullable()->after('courier_tracking_id');
            $table->timestamp('courier_booked_at')->nullable()->after('courier_status');
            $table->json('courier_meta')->nullable()->after('courier_booked_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'courier_provider', 'courier_tracking_id', 'courier_status',
                'courier_booked_at', 'courier_meta',
            ]);
        });
        Schema::dropIfExists('courier_configs');
    }
};
