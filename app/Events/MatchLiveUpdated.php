<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Real-time match update for the mobile app.
 *
 * Sent on two PUBLIC channels (no auth needed, scores are public):
 *   - "match.{matchId}"  -> match detail / live scoring screens
 *   - "matches"          -> match list / home screens (live score cards)
 * Event name on the socket: "match.updated".
 *
 * The payload is kept small (Pusher / Reverb limit is 10 KB). It carries the score, status and
 * latest raid; the app re-fetches heavier screens (scoreboard, play-by-play) over REST on receipt.
 */
class MatchLiveUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public int $matchId,
        public array $payload,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new Channel(self::matchChannel($this->matchId)),
            new Channel(self::LIST_CHANNEL),
        ];
    }

    public const LIST_CHANNEL = 'matches';

    public static function matchChannel(int $matchId): string
    {
        return "match.{$matchId}";
    }

    public function broadcastAs(): string
    {
        return 'match.updated';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
