<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When true, the partner may see every match (no per-tournament / per-match grants needed).
        Schema::table('broadcast_partners', function (Blueprint $table) {
            $table->boolean('all_matches')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('broadcast_partners', function (Blueprint $table) {
            $table->dropColumn('all_matches');
        });
    }
};
