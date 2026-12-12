<?php

namespace Tests\Feature;

use App\Models\Tournament;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Tournament status follows the dates in India time: the end date is included, so a tournament
 * ending on 12 Dec is live until 23:59 on 12 Dec and completed from 00:00 on 13 Dec.
 */
class TournamentStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        // PHP 8.6 deprecation in this Laravel class becomes an exception in the first request otherwise.
        @class_exists(\Illuminate\Session\ArraySessionHandler::class);

        parent::setUp();
        config(['app.tournament_timezone' => 'Asia/Kolkata']);
        $this->user = User::factory()->create();
        Passport::actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tournament(string $name, ?string $start, ?string $end, string $stored = 'upcoming'): Tournament
    {
        return Tournament::create([
            'name' => $name,
            'start_date' => $start,
            'end_date' => $end,
            'status' => $stored,
            'created_by' => $this->user->id,
        ]);
    }

    /** IST wall-clock time => test "now" (the server runs in UTC). */
    private function atIndiaTime(string $datetime): void
    {
        Carbon::setTestNow(Carbon::parse($datetime, 'Asia/Kolkata')->utc());
    }

    public function test_end_date_is_included_until_2359_india_time(): void
    {
        $t = $this->tournament('Cup', 'December 10, 2026', 'December 12, 2026');

        $this->atIndiaTime('2026-12-09 23:59:59');
        $this->assertSame('upcoming', $t->fresh()->status);

        $this->atIndiaTime('2026-12-10 00:00:00');
        $this->assertSame('live', $t->fresh()->status);

        $this->atIndiaTime('2026-12-12 10:00:00');
        $this->assertSame('live', $t->fresh()->status);

        $this->atIndiaTime('2026-12-12 23:59:59');
        $this->assertSame('live', $t->fresh()->status);

        $this->atIndiaTime('2026-12-13 00:00:00');
        $this->assertSame('completed', $t->fresh()->status);
    }

    public function test_status_ignores_a_wrong_stored_value(): void
    {
        $this->atIndiaTime('2026-12-12 12:00:00');
        $t = $this->tournament('Cup', 'December 1, 2026', 'December 12, 2026', 'completed');

        $this->assertSame('live', $t->fresh()->status);
    }

    public function test_date_formats_are_parsed(): void
    {
        $this->assertSame('2026-12-12', Tournament::parseDay('December 12, 2026'));
        $this->assertSame('2026-12-05', Tournament::parseDay('December 5, 2026'));
        $this->assertSame('2026-12-12', Tournament::parseDay('2026-12-12'));
        $this->assertSame('2026-11-12', Tournament::parseDay('12-11-2026'));
        $this->assertSame('2026-11-12', Tournament::parseDay('12/11/2026'));
        $this->assertNull(Tournament::parseDay(''));
        $this->assertNull(Tournament::parseDay(null));
        $this->assertNull(Tournament::parseDay('not a date'));
    }

    public function test_without_dates_the_stored_status_is_kept(): void
    {
        $t = $this->tournament('No dates', null, null, 'upcoming');

        $this->assertSame('upcoming', $t->fresh()->status);
    }

    public function test_list_filters_follow_the_same_rule_and_do_not_write_status(): void
    {
        $this->atIndiaTime('2026-12-12 23:30:00');
        $endsToday = $this->tournament('Ends today', 'December 10, 2026', 'December 12, 2026');
        $ended = $this->tournament('Ended', 'December 1, 2026', 'December 11, 2026');
        $future = $this->tournament('Future', 'December 13, 2026', 'December 20, 2026');

        $names = fn(string $status) => collect(
            $this->getJson("/api/tournament/list?status={$status}")->assertOk()->json('data.data')
        )->mapWithKeys(fn($t) => [$t['name'] => $t['status']])->all();

        $this->assertSame(['Ends today' => 'live'], $names('live'));
        $this->assertSame(['Ended' => 'completed'], $names('completed'));
        $this->assertSame(['Future' => 'upcoming'], $names('upcoming'));

        // Listing no longer overwrites the stored column.
        $this->assertSame(
            ['upcoming', 'upcoming', 'upcoming'],
            DB::table('tournaments')->whereIn('id', [$endsToday->id, $ended->id, $future->id])->orderBy('id')->pluck('status')->all()
        );

        // Just after midnight India time, "Ends today" moves to completed.
        $this->atIndiaTime('2026-12-13 00:00:01');
        $this->assertSame(['Ended' => 'completed', 'Ends today' => 'completed'], collect($names('completed'))->sortKeys()->all());
    }

    public function test_dates_are_kept_in_sync_on_update(): void
    {
        $t = $this->tournament('Cup', 'December 1, 2026', 'December 12, 2026');
        $t->update(['end_date' => 'December 20, 2026']);

        $this->assertSame('2026-12-20', (string) DB::table('tournaments')->where('id', $t->id)->value('ends_on'));
    }
}
