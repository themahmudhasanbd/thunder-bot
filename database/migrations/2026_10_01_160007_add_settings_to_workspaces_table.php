<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->json('settings')->nullable()->after('slug');
            // Encrypted long-lived Meta user token from OAuth connect (never exposed via API).
            $table->text('meta_user_token')->nullable()->after('settings');
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn(['settings', 'meta_user_token']);
        });
    }
};
