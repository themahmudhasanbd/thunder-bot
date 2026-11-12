<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id');
            $table->uuid('product_source_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('file_name');
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('mime', 120)->nullable();
            $table->string('parse_mode', 20)->default('direct'); // direct | ai
            $table->unsignedInteger('rows_parsed')->default(0);
            $table->unsignedInteger('rows_created')->default(0);
            $table->unsignedInteger('rows_skipped')->default(0);
            $table->string('status', 20)->default('previewed'); // previewed | confirmed | failed
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'created_at']);
            $table->index('product_source_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_imports');
    }
};
