<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Channel-aware conversations (Messenger + Instagram DM groundwork).
     * Instagram sender IDs live in a different ID namespace than Messenger
     * PSIDs, but the unique key becomes (page_id, psid, channel) anyway.
     */
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('channel', 20)->default('messenger')->after('psid');
            $table->dropUnique('conversations_page_id_psid_unique');
            $table->unique(['page_id', 'psid', 'channel']);
            $table->index(['page_id', 'channel']);
        });

        Schema::table('pages', function (Blueprint $table) {
            $table->string('instagram_id')->nullable()->after('page_id');
        });
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->dropColumn('instagram_id');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['page_id', 'channel']);
            $table->dropUnique('conversations_page_id_psid_channel_unique');
            $table->unique(['page_id', 'psid']);
            $table->dropColumn('channel');
        });
    }
};
