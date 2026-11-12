<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('page_id');
            $table->foreign('page_id')->references('id')->on('pages')->cascadeOnDelete();
            $table->string('psid');
            $table->string('status')->default('bot');
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->unique(['page_id', 'psid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
