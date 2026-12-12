<?php

use App\Models\Tournament;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * start_date / end_date are free text from the app ("December 12, 2026"), which MySQL DATE() cannot
 * read, so the status filters did not work. starts_on / ends_on hold the same dates as real DATE
 * values. The model fills them on every save; this migration fills them for existing rows.
 * start_date / end_date are not changed (the app reads them as they are).
 *
 * Production: php artisan migrate --path=database/migrations/2026_12_12_000001_add_starts_on_ends_on_to_tournaments_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->date('starts_on')->nullable()->after('end_date')->index();
            $table->date('ends_on')->nullable()->after('starts_on')->index();
        });

        DB::table('tournaments')->select(['id', 'start_date', 'end_date'])->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('tournaments')->where('id', $row->id)->update([
                        'starts_on' => Tournament::parseDay($row->start_date),
                        'ends_on' => Tournament::parseDay($row->end_date),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropIndex(['starts_on']);
            $table->dropIndex(['ends_on']);
            $table->dropColumn(['starts_on', 'ends_on']);
        });
    }
};
