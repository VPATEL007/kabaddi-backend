<?php

namespace App\Services\Match;

use App\Enums\MatchStatus;
use App\Models\GameMatch;
use App\Services\Scoreboard\ScoreboardServiceInterface;
use Throwable;

/**
 * Keeps matches.team_a_score / team_b_score equal to the scoreboard totals.
 *
 * Called after every change that can move the score (raid store / update / undo / skip,
 * event store / update / delete, match update). Scores are kept only for live or completed
 * matches; any other status (e.g. a match undone back to upcoming) clears them to null.
 */
class MatchScoreSyncer
{
    public function __construct(private ScoreboardServiceInterface $scoreboard) {}

    public function sync(int $matchId): void
    {
        try {
            $match = GameMatch::find($matchId);
            if (!$match) {
                return;
            }

            if (!self::keepsScore($match->status)) {
                if ($match->team_a_score !== null || $match->team_b_score !== null) {
                    GameMatch::whereKey($matchId)->update(['team_a_score' => null, 'team_b_score' => null]);
                }
                return;
            }

            $totals = [];
            foreach ($this->scoreboard->getMatchScoreboard($matchId)->teamBreakdowns ?? [] as $team) {
                $totals[$team->teamId] = $team->totalPoints;
            }

            GameMatch::whereKey($matchId)->update([
                'team_a_score' => $totals[$match->team_a_id] ?? 0,
                'team_b_score' => $totals[$match->team_b_id] ?? 0,
            ]);
        } catch (Throwable $e) {
            report($e); // never break scoring because of the stored score; the scoreboard stays correct
        }
    }

    /**
     * Live (1st half, 2nd half, timeout, ongoing) or completed.
     */
    public static function keepsScore(MatchStatus|string|null $status): bool
    {
        $status = $status instanceof MatchStatus ? $status->value : $status;

        return in_array($status, [...MatchStatus::isLive(), MatchStatus::COMPLETED->value], true);
    }
}
