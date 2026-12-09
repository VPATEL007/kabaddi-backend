<?php

namespace App\Services\Realtime;

use App\Enums\MatchStatus;
use App\Events\MatchLiveUpdated;
use App\Models\GameMatch;
use App\Models\Raid;
use Throwable;

/**
 * Pushes real-time match updates to the mobile app (public channels, see MatchLiveUpdated).
 *
 * Unlike the broadcaster partner feed, this always runs: it does not depend on the feed being
 * switched on. Scoring code reaches it through BroadcastPublisher::trigger(), so every place
 * that changes a match (raid, undo, skip, card, substitution, status, events) is covered.
 *
 * The push runs after the HTTP response is sent to the scorer, and several changes in one
 * request collapse into one push per match. Registered as a singleton.
 */
class MatchRealtimeNotifier
{
    /** @var array<int, string> matchId => event name */
    private array $pending = [];

    private bool $flushRegistered = false;

    public function notify(int $matchId, string $event, bool $priority = false): void
    {
        if ($priority || !isset($this->pending[$matchId])) {
            $this->pending[$matchId] = $event;
        }

        if (!$this->flushRegistered) {
            $this->flushRegistered = true;
            app()->terminating(fn() => $this->flush());
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->flushRegistered = false;

        foreach ($pending as $matchId => $event) {
            $this->send($matchId, $event);
        }
    }

    /**
     * Builds and sends one update now. Never throws: a socket failure must not break scoring.
     */
    public function send(int $matchId, string $event): void
    {
        try {
            $payload = $this->payload($matchId, $event);
            if ($payload) {
                broadcast(new MatchLiveUpdated($matchId, $payload));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function payload(int $matchId, string $event): ?array
    {
        $match = GameMatch::with(['teamA:id,name,logo', 'teamB:id,name,logo'])->find($matchId);
        if (!$match) {
            return null;
        }

        $status = $match->status instanceof MatchStatus ? $match->status : MatchStatus::tryFrom((string) $match->status);
        $lastRaid = Raid::where('match_id', $matchId)->orderByDesc('id')->first();

        return [
            'event' => $event,
            'match_id' => $match->id,
            'tournament_id' => $match->tournament_id,
            'status' => $status?->value,
            'status_label' => $status?->label(),
            'is_live' => $status && in_array($status->value, MatchStatus::isLive(), true),
            'current_half' => $match->currentHalf(),
            'team_a' => $this->team($match->teamA, $match->team_a_id, $match->team_a_score),
            'team_b' => $this->team($match->teamB, $match->team_b_id, $match->team_b_score),
            'winner_team_id' => $match->winner_team_id,
            'last_raid' => $lastRaid ? [
                'id' => $lastRaid->id,
                'raid_number' => $lastRaid->raid_number,
                'half' => $lastRaid->half,
                'raid_team_id' => $lastRaid->raid_team_id,
                'raider_id' => $lastRaid->raider_id,
                'outcome' => $lastRaid->outcome,
                'bonus_point' => (bool) $lastRaid->bonus_point,
                'super_raid' => (bool) $lastRaid->super_raid,
                'super_tackle' => (bool) $lastRaid->super_tackle,
                'all_out' => (bool) $lastRaid->all_out,
                'is_do_or_die' => (bool) $lastRaid->is_do_or_die,
            ] : null,
            'sent_at' => now()->toIso8601String(),
        ];
    }

    private function team($team, ?int $teamId, ?int $score): array
    {
        return [
            'id' => $teamId,
            'name' => $team?->name,
            'logo' => $team?->logo ? asset('storage/' . $team->logo) : null,
            'score' => (int) ($score ?? 0),
        ];
    }
}
