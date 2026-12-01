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
        Schema::create('connections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('provider');
            $table->string('provider_user_id');
            $table->string('username');
            $table->string('display_name')->nullable();
            $table->string('status')->default('connected');
            $table->string('schedule')->default('weekly');
            $table->string('schedule_time', 5);
            $table->string('schedule_timezone')->nullable();
            $table->unsignedInteger('retention_keep_last')->nullable();
            $table->unsignedInteger('retention_max_age_days')->nullable();
            $table->timestamp('next_backup_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('last_changed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_user_id']);
            $table->index(['status', 'next_backup_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('connections');
    }
};
