<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('list_versions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $table->string('media_type')->default('anime');
            $table->unsignedInteger('version_number');
            $table->string('content_hash', 64);
            $table->unsignedSmallInteger('hash_format_version');
            $table->unsignedInteger('entry_count');
            $table->json('change_summary')->nullable();
            $table->timestamp('created_at');

            $table->unique(['connection_id', 'media_type', 'version_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('list_versions');
    }
};
