<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gives every kind of list an account backs up, anime or manga, its own row.
 *
 * Each list has its own versions, so the pointers to its current and previous version and the times of its last sync
 * and last change live on the row of the list they belong to. A connection keeps its own last sync and last change,
 * which is the latest of any of its lists.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('connection_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $table->string('media_type');
            $table->boolean('enabled')->default(true);
            $table->foreignId('current_version_id')->nullable()->constrained('list_versions')->nullOnDelete();
            $table->foreignId('previous_version_id')->nullable()->constrained('list_versions')->nullOnDelete();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('last_changed_at')->nullable();

            $table->unique(['connection_id', 'media_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('connection_lists');
    }
};
