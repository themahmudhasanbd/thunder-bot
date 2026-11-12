<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key')->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestamp('superseded_at')->nullable()->after('trial_ends_at');
            $table->boolean('cancel_at_period_end')->default(false)->after('superseded_at');
            $table->string('cancel_reason')->nullable()->after('cancel_at_period_end');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['superseded_at', 'cancel_at_period_end', 'cancel_reason']);
        });

        Schema::dropIfExists('platform_settings');
    }
};
