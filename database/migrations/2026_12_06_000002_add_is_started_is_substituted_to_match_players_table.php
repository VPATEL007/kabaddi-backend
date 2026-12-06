<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('match_players', function (Blueprint $table) {
            $table->boolean('is_started')->default(false)->after('is_substitute')
                ->comment('Was in the starting lineup; set once before the match starts, never changed by substitutions');
            $table->boolean('is_substituted')->default(false)->after('is_started')
                ->comment('Was picked as a substitute in the original lineup; set once, never changed by substitutions');
        });

        // Matches that have not started yet: the current lineup IS the original lineup.
        // Started / completed matches cannot be recovered (substitutions already changed is_playing).
        DB::table('match_players')
            ->whereIn('match_id', DB::table('matches')->where('status', 'upcoming')->select('id'))
            ->update([
                'is_started' => DB::raw('is_playing'),
                'is_substituted' => DB::raw('is_substitute'),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('match_players', function (Blueprint $table) {
            $table->dropColumn(['is_started', 'is_substituted']);
        });
    }
};
