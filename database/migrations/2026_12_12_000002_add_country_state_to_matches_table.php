<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The create / update match calls send country and state, which were dropped because the
 * matches table had no columns for them. Existing matches stay NULL.
 *
 * Production: php artisan migrate --path=database/migrations/2026_12_12_000002_add_country_state_to_matches_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->string('country')->nullable()->after('ground_type');
            $table->string('state')->nullable()->after('country');
        });
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn(['country', 'state']);
        });
    }
};
