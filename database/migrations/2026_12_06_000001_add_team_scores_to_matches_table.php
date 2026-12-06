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
        Schema::table('matches', function (Blueprint $table) {
            $table->unsignedInteger('team_a_score')->nullable()->after('team_b_id')
                ->comment('Latest total score of team_a_id; kept only while the match is live or completed');
            $table->unsignedInteger('team_b_score')->nullable()->after('team_a_score')
                ->comment('Latest total score of team_b_id; kept only while the match is live or completed');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn(['team_a_score', 'team_b_score']);
        });
    }
};
