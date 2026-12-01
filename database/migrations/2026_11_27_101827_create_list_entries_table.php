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
        Schema::create('list_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('list_version_id')->constrained()->cascadeOnDelete();
            $table->string('provider_media_id');
            $table->string('title');
            $table->string('entry_hash', 64);
            $table->json('data');

            $table->unique(['list_version_id', 'provider_media_id']);
            $table->index(['list_version_id', 'title']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('list_entries');
    }
};
