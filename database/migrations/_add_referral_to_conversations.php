<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('referral_ref', 255)->nullable()->after('human_active_until');
            $table->string('referral_source', 64)->nullable()->after('referral_ref');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['referral_ref', 'referral_source']);
        });
    }
};
