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
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            // Restricted so that run history is never lost by deleting a connection.
            $table->foreignId('connection_id')->constrained()->restrictOnDelete();
            $table->string('media_type')->default('anime');
            $table->string('trigger');
            $table->string('status')->default('running');
            // Run history outlives the snapshot it produced.
            $table->foreignId('snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('added_count')->default(0);
            $table->unsignedInteger('removed_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->text('error')->nullable();

            $table->index(['connection_id', 'started_at']);
            $table->index(['connection_id', 'media_type']);
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
    }
};
