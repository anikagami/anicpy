<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Anica is a public OAuth client with a pinned ID, so its shared configuration needs no administrator
     * setup. The values are written out here rather than read from application code because a migration
     * must keep describing what it did at the time.
     */
    public function up(): void
    {
        DB::table('provider_configurations')->insertOrIgnore([
            'provider' => 'anica',
            'client_id' => '1e74e468-586c-4634-af6a-5aaf2d85c825',
            'client_secret' => null,
            'callback_url' => null,
            'settings' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('provider_configurations')->where('provider', 'anica')->delete();
    }
};
