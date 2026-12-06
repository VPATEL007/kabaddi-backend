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
            $table->string('tournament_type')->nullable()->after('stage')->comment('From the create-match "category" field');
            $table->string('gender')->nullable()->after('tournament_type');
            $table->string('ground_type')->nullable()->after('gender');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn(['tournament_type', 'gender', 'ground_type']);
        });
    }
};
