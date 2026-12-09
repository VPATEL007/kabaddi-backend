<?php

namespace Tests\Feature;

use App\Events\MatchLiveUpdated;
use App\Models\GameMatch;
use App\Models\Team;
use App\Models\User;
use App\Services\Broadcast\BroadcastPublisher;
use App\Services\Realtime\MatchRealtimeNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\Passport;
use Tests\TestCase;

class MatchRealtimeTest extends TestCase
{
    use RefreshDatabase;

    private function makeMatch(string $status = 'first_half'): GameMatch
    {
        $user = User::factory()->create();
        $a = Team::create(['name' => 'Tigers', 'created_by' => $user->id]);
        $b = Team::create(['name' => 'Lions', 'created_by' => $user->id]);

        $match = GameMatch::create([
            'title' => 'Tigers vs Lions',
            'team_a_id' => $a->id,
            'team_b_id' => $b->id,
            'status' => $status,
            'created_by' => $user->id,
        ]);
        GameMatch::whereKey($match->id)->update(['team_a_score' => 12, 'team_b_score' => 9]);

        return $match;
    }

    public function test_event_goes_to_match_and_list_channels(): void
    {
        $event = new MatchLiveUpdated(5, ['event' => 'raid.completed']);

        $this->assertSame(['match.5', 'matches'], array_map(fn($c) => $c->name, $event->broadcastOn()));
        $this->assertSame('match.updated', $event->broadcastAs());
    }

    public function test_trigger_pushes_mobile_event_even_without_partner_feed(): void
    {
        Event::fake([MatchLiveUpdated::class]);
        $match = $this->makeMatch('upcoming'); // upcoming: partner feed is never auto-started

        $publisher = app(BroadcastPublisher::class);
        $publisher->trigger($match->id, BroadcastPublisher::EVENT_LINEUP);
        $publisher->trigger($match->id, BroadcastPublisher::EVENT_CORRECTED);
        $publisher->trigger($match->id, BroadcastPublisher::EVENT_CARD);
        app(MatchRealtimeNotifier::class)->flush();

        Event::assertDispatchedTimes(MatchLiveUpdated::class, 1); // collapsed into one push
        Event::assertDispatched(MatchLiveUpdated::class, function (MatchLiveUpdated $e) use ($match) {
            $p = $e->payload;

            return $e->matchId === $match->id
                && $p['event'] === 'match.corrected' // a correction wins
                && $p['status'] === 'upcoming'
                && $p['is_live'] === false
                && $p['team_a']['name'] === 'Tigers' && $p['team_a']['score'] === 12
                && $p['team_b']['score'] === 9
                && $p['last_raid'] === null;
        });
    }

    public function test_realtime_endpoints(): void
    {
        $match = $this->makeMatch();
        Passport::actingAs(User::factory()->create());

        config(['broadcasting.default' => 'pusher', 'broadcasting.connections.pusher.key' => 'abc']);
        $this->getJson('/api/realtime/config')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.connection.key', 'abc')
            ->assertJsonPath('data.channels.match', 'match.{match_id}')
            ->assertJsonMissingPath('data.connection.secret');

        $this->getJson("/api/realtime/match/{$match->id}")
            ->assertOk()
            ->assertJsonPath('data.is_live', true)
            ->assertJsonPath('data.status_label', '1st Half')
            ->assertJsonPath('data.team_b.score', 9);
    }
}
