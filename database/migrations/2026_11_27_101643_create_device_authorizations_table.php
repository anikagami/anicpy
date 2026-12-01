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
        Schema::create('device_authorizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_configuration_id')->constrained()->cascadeOnDelete();
            $table->foreignId('connection_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('device_code');
            $table->string('user_code');
            $table->string('verification_uri');
            $table->string('verification_uri_complete')->nullable();
            $table->timestamp('expires_at');
            $table->unsignedSmallInteger('polling_interval')->default(5);
            $table->timestamp('next_poll_at')->nullable();
            $table->string('state')->default('pending');
            $table->timestamps();

            $table->index(['state', 'expires_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('device_authorizations');
    }
};
