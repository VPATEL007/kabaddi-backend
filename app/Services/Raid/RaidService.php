<?php

namespace App\Services\Raid;

use App\Enums\MatchStatus;
use App\Models\EventLog;
use App\Models\GameMatch;
use App\Models\Raid;
use App\Services\Broadcast\BroadcastPublisher;
use App\Services\Match\MatchScoreSyncer;
use App\Services\Scoreboard\ScoreboardServiceInterface;
use Exception;
use Illuminate\Support\Facades\DB;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class RaidService implements RaidServiceInterface
{
    public function getRaidsByMatch(int $matchId): LengthAwarePaginator
    {
        $perPage = (int) request()->get('per_page', 15);
        $perPage = $perPage > 0 ? $perPage : 15;
        return Raid::with(['defenders', 'tacklers', 'defenderLineouts'])
            ->where('match_id', $matchId)
            ->orderBy('raid_number', 'asc')
            ->paginate($perPage);
    }

    public function store(int $matchId, array $data): Raid
    {
        $match = GameMatch::with(['teams', 'matchPlayers'])->findOrFail($matchId);
        $matchTeamIds = $match->teams()->pluck('team_id')->toArray();

        if (!in_array($data['raid_team_id'], $matchTeamIds)) {
            throw new Exception('Selected team is not part of this match.');
        }

        $validPlayers = $match->matchPlayers()
            ->where('team_id', $data['raid_team_id'])
            // ->where('is_playing', true)
            ->pluck('user_id')
            ->toArray();

        if (!in_array($data['raider_id'], $validPlayers)) {
            throw new Exception('Raider is not a playing member of this team.', 200);
        }

        // $lastRaid = Raid::where('match_id', $matchId)
        //     ->latest('raid_number')
        //     ->first();

        // if ($lastRaid && $lastRaid->raid_team_id == $data['raid_team_id']) {
        //     throw new \Exception('Raid must alternate between teams.');
        // }

        // if ($lastRaid && $data['half'] < $lastRaid->half) {
        //     throw new \Exception('Half cannot go backwards.');
        // }

        // $outs = collect($data['defenders'] ?? [])
        //     ->where('is_out', true)
        //     ->count();

        // if (($data['super_raid'] ?? false) && $outs < 3) {
        //     throw new \Exception('Super raid requires at least 3 defenders out.');
        // }

        $raidNumber = Raid::query()->where('match_id', $matchId)
            ->orderBy('raid_number', 'desc')
            ->value('raid_number') ?? 0;
        $raidNumber += 1;

        DB::transaction(function () use ($matchId, $data, $raidNumber, $match) {
            $teamIds = $match->teams->pluck('team_id');

            $snapshot = $match->matchPlayers->map(function ($player) {
                return [
                    'id' => $player->id,
                    'user_id' => $player->user_id,
                    'team_id' => $player->team_id,
                    'is_playing' => $player->is_playing,
                    'updated_at' => $player->updated_at ? $player->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })->toArray();

            $defendingTeamId = $teamIds->first(function ($id) use ($data) {
                return $id != $data['raid_team_id'];
            });

            $raid = Raid::create([
                'match_id' => $matchId,
                'raid_number' => $raidNumber,
                'half' => $data['half'],
                'raid_team_id' => $data['raid_team_id'],
                'raider_id' => $data['raider_id'],
                'outcome' => $data['outcome'],
                'bonus_point' => $data['bonus_point'] ?? false,
                'super_raid' => $data['super_raid'] ?? false,
                'super_tackle' => $data['super_tackle'] ?? false,
                'raider_lineout' => $data['raider_lineout'] ?? false,
                'all_out' => $data['all_out'] ?? false,
                'is_do_or_die' => $data['is_do_or_die'] ?? false,
                'state_snapshot' => $snapshot,
                'lineup_snapshot' => $this->lineupSnapshot($match),
            ]);

            // Save defenders
            foreach ($data['defenders'] ?? [] as $defender) {
                if ($data['outcome'] == 'successful') {

                    $raid->defenders()->create([
                        'raid_id' => $raid->id,
                        'user_id' => $defender,
                    ]);

                    $match->matchPlayers()
                        ->where('user_id', $defender)
                        ->update([
                            'is_playing' => false,
                            'updated_at' => now(),
                        ]);
                }
            }

            if ($data['outcome'] == 'unsuccessful') {
                $match->matchPlayers()
                    ->where('user_id', $data['raider_id'])
                    ->update([
                        'is_playing' => false,
                        'updated_at' => now(),
                    ]);
            }

            // Save tacklers
            if (isset($data['tackler'])) {
                $raid->tacklers()->create([
                    'raid_id' => $raid->id,
                    'user_id' => $data['tackler'],
                ]);
                $this->revivePlayers($match, $defendingTeamId, 1);
            }

            // Store defender lineouts
            if (!empty($data['defender_lineouts'])) {
                foreach ($data['defender_lineouts'] as $defenderId) {
                    $raid->defenderLineouts()->create([
                        'raid_id' => $raid->id,
                        'match_id' => $raid->match_id,
                        'defender_id' => $defenderId,
                    ]);

                    // Player OUT
                    $match->matchPlayers()
                        ->where('user_id', $defenderId)
                        ->update([
                            'is_playing' => false,
                            'updated_at' => now(),
                        ]);
                }
            }
            if ($data['half'] == 1) {
                $match->status = MatchStatus::FIRST_HALF;
            } else if ($data['half'] == 2) {
                $match->status = MatchStatus::SECOND_HALF;
            }
            $match->save();

            // Calculate raid points
            $pointsEarned = 0;

            // 1 point per defender out
            $pointsEarned += count($data['defenders'] ?? []);
            $pointsEarned += count($data['defender_lineouts'] ?? []);

            // Bonus
            // if (!empty($data['bonus_point'])) {
            //     $pointsEarned += 1;
            // }

            // Super tackle gives defending team 2 points
            if (!empty($data['super_tackle'])) {

                // Raider OUT
                $match->matchPlayers()
                    ->where('user_id', $data['raider_id'])
                    ->update([
                        'is_playing' => false,
                        'updated_at' => now(),
                    ]);

                // Defending team revives 2 players
                // $this->revivePlayers($match, $defendingTeamId, 1);
            }

            if ($pointsEarned > 0) {
                $this->revivePlayers($match, $data['raid_team_id'], $pointsEarned);
            }

            // Raider lineout
            if (!empty($data['raider_lineout'])) {
                $match->matchPlayers()
                    ->where('user_id', $data['raider_id'])
                    ->update([
                        'is_playing' => false,
                        'updated_at' => now(),
                    ]);
                $this->revivePlayers($match, $defendingTeamId, 1);
            }

            $remaining = $match->matchPlayers()
                ->where('team_id', $defendingTeamId)
                ->where('is_substitute', false)
                ->where('is_playing', true)
                ->count();

            if ($remaining == 0) {
                // Revive entire team
                $match->matchPlayers()
                    ->where('team_id', $defendingTeamId)
                    ->where('is_substitute', false)
                    ->update([
                        'is_playing' => true,
                        'updated_at' => now(),
                    ]);
            }

            if ($data['outcome'] == 'unsuccessful' && ($data['all_out'] ?? false)) {
                $match->matchPlayers()
                    ->where('team_id', $data['raid_team_id'])
                    ->where('is_substitute', false)
                    ->update([
                        'is_playing' => true,
                        'updated_at' => now(),
                    ]);
            }
        });
        $raid = Raid::with(['defenders', 'tacklers', 'defenderLineouts'])
            ->where('match_id', $matchId)
            ->where('raid_number', $raidNumber)
            ->first();

        $scoreService = app(ScoreboardServiceInterface::class);
        $scoreboard = $scoreService->getMatchScoreboard($match->id);
        $data['teamBreakdowns'] = $scoreboard->teamBreakdowns ?? [];

        EventLog::create([
            'match_id' => $matchId,
            'raid_id' => $raid->id,
            'team_id' => $data['raid_team_id'],
            'half' => $data['half'],
            'raid_number' => $raidNumber,
            'summary' => $data['event_summary'],
            'score_after_raid' => $data['teamBreakdowns'] ?? [],
        ]);

        app(MatchScoreSyncer::class)->sync($matchId);

        app(BroadcastPublisher::class)->trigger($matchId, BroadcastPublisher::EVENT_RAID_COMPLETED);

        return $raid->load(['defenders', 'tacklers', 'defenderLineouts']);
    }

    public function update(int $matchId, int $raidId, array $data): Raid
    {
        $match = GameMatch::with(['teams', 'matchPlayers'])->findOrFail($matchId);

        $raid = Raid::where('match_id', $matchId)->findOrFail($raidId);

        DB::transaction(function () use ($matchId, $raidId, $data, $match, $raid) {

            $raidNumber = $raid->raid_number;

            // Update raid
            $raid->update([
                'raider_id' => $data['raider_id'],
                'outcome' => $data['outcome'],
                'bonus_point' => $data['bonus_point'] ?? false,
                'super_raid' => $data['super_raid'] ?? false,
                'super_tackle' => $data['super_tackle'] ?? false,
                'raider_lineout' => $data['raider_lineout'] ?? false,
                'all_out' => $data['all_out'] ?? false,
                'is_do_or_die' => $data['is_do_or_die'] ?? $raid->is_do_or_die, // not sent = keep current
            ]);

            // Delete old relations
            $raid->defenders()->delete();
            $raid->tacklers()->delete();
            $raid->defenderLineouts()->delete();

            // Save defenders
            foreach ($data['defenders'] ?? [] as $defender) {
                $raid->defenders()->create([
                    'raid_id' => $raid->id,
                    'user_id' => $defender,
                ]);
            }

            // Save tackler
            if (!empty($data['tackler'])) {
                $raid->tacklers()->create([
                    'raid_id' => $raid->id,
                    'user_id' => $data['tackler'],
                ]);
            }

            // Save defender lineouts
            if (!empty($data['defender_lineouts'])) {
                foreach ($data['defender_lineouts'] as $defenderId) {
                    $raid->defenderLineouts()->create([
                        'raid_id' => $raid->id,
                        'match_id' => $raid->match_id,
                        'defender_id' => $defenderId,
                    ]);
                }
            }

            /*
            RESET MATCH STATE
            */
            $match->matchPlayers()
                ->where('is_substitute', false)
                ->update([
                    'is_playing' => true,
                    'updated_at' => now()
                ]);

            /*
            REPLAY RAIDS
            */

            $raids = Raid::with(['defenders', 'tacklers', 'defenderLineouts'])
                ->where('match_id', $matchId)
                ->orderBy('raid_number')
                ->get();

            foreach ($raids as $r) {

                // Successful raid → defenders OUT
                if ($r->outcome == 'successful') {

                    foreach ($r->defenders as $defender) {

                        $match->matchPlayers()
                            ->where('user_id', $defender->user_id)
                            ->update([
                                'is_playing' => false,
                                'updated_at' => now()
                            ]);
                    }
                }

                // Defender lineouts
                foreach ($r->defenderLineouts as $lineout) {

                    $match->matchPlayers()
                        ->where('user_id', $lineout->defender_id)
                        ->update([
                            'is_playing' => false,
                            'updated_at' => now()
                        ]);
                }

                // Raider OUT
                if ($r->outcome == 'unsuccessful' || $r->raider_lineout) {

                    $match->matchPlayers()
                        ->where('user_id', $r->raider_id)
                        ->update([
                            'is_playing' => false,
                            'updated_at' => now()
                        ]);
                }
            }

            /*
            UPDATE SCOREBOARD
            */

            $scoreService = app(ScoreboardServiceInterface::class);
            $scoreboard = $scoreService->getMatchScoreboard($match->id);

            $raid->eventLog()->update([
                'summary' => $data['event_summary'] ?? '',
                'score_after_raid' => $scoreboard->teamBreakdowns ?? []
            ]);
        });

        app(MatchScoreSyncer::class)->sync($matchId);

        app(BroadcastPublisher::class)->trigger($matchId, BroadcastPublisher::EVENT_CORRECTED);

        return $raid->load(['defenders', 'tacklers', 'defenderLineouts']);
    }

    public function undoLastRaid(int $matchId): void
    {
        $match = GameMatch::with(['teams', 'matchPlayers'])->findOrFail($matchId);

        DB::transaction(function () use ($match) {
            $lastRaid = Raid::where('match_id', $match->id)
                ->latest('raid_number')
                ->firstOrFail();

            if ($lastRaid->state_snapshot) {
                foreach ($lastRaid->state_snapshot as $state) {
                    DB::table('match_players')->where('id', $state['id'])->update([
                        'is_playing' => $state['is_playing'],
                        'updated_at' => $state['updated_at'],
                    ]);
                }
            }

            // Clean up relations
            $lastRaid->defenders()->delete();
            $lastRaid->tacklers()->delete();
            $lastRaid->defenderLineouts()->delete();

            $lastRaid->eventLog()->delete();
            $lastRaid->delete();
        });

        $lastRaid = Raid::where('match_id', $match->id)
            ->latest('raid_number')
            ->first();

        if ($lastRaid) {
            if ($lastRaid->half == 1) {
                $match->status = MatchStatus::FIRST_HALF;
            } else if ($lastRaid->half == 2) {
                $match->status = MatchStatus::SECOND_HALF;
            }
        } else {
            $match->status = MatchStatus::UPCOMING;
        }
        $match->save();

        app(MatchScoreSyncer::class)->sync($match->id);

        app(BroadcastPublisher::class)->trigger($match->id, BroadcastPublisher::EVENT_CORRECTED);
    }

    public function skip(int $matchId, array $data): Raid
    {
        $match = GameMatch::with(['teams', 'matchPlayers'])->findOrFail($matchId);
        $matchTeamIds = $match->teams()->pluck('team_id')->toArray();

        if (!in_array($data['raid_team_id'], $matchTeamIds)) {
            throw new Exception('Selected team is not part of this match.');
        }

        $raidNumber = Raid::query()->where('match_id', $matchId)
            ->orderBy('raid_number', 'desc')
            ->value('raid_number') ?? 0;
        $raidNumber += 1;

        DB::transaction(function () use ($matchId, $data, $raidNumber, $match) {

            $snapshot = $match->matchPlayers->map(function ($player) {
                return [
                    'id' => $player->id,
                    'user_id' => $player->user_id,
                    'team_id' => $player->team_id,
                    'is_playing' => $player->is_playing,
                    'updated_at' => $player->updated_at ? $player->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })->toArray();

            $raid = Raid::create([
                'match_id' => $matchId,
                'raid_number' => $raidNumber,
                'half' => $data['half'],
                'raid_team_id' => $data['raid_team_id'],
                'outcome' => "skipped",
                'state_snapshot' => $snapshot,
                'lineup_snapshot' => $this->lineupSnapshot($match),
            ]);
        });

        $raid = Raid::with(['defenders', 'tacklers', 'defenderLineouts'])
            ->where('match_id', $matchId)
            ->where('raid_number', $raidNumber)
            ->first();

        $scoreService = app(ScoreboardServiceInterface::class);
        $scoreboard = $scoreService->getMatchScoreboard($match->id);
        $data['teamBreakdowns'] = $scoreboard->teamBreakdowns ?? [];

        EventLog::create([
            'match_id' => $matchId,
            'type' => 'skip',
            'team_id' => $data['raid_team_id'],
            'raid_id' => $raid->id,
            'half' => $data['half'],
            'raid_number' => $raidNumber,
            'summary' => $data['event_summary'] ?? 'Raid skipped',
            'score_after_raid' => $data['teamBreakdowns'] ?? [],
        ]);

        app(MatchScoreSyncer::class)->sync($matchId);

        app(BroadcastPublisher::class)->trigger($matchId, BroadcastPublisher::EVENT_RAID_SKIPPED);

        return $raid->load(['defenders', 'tacklers', 'defenderLineouts']);
    }

    private function revivePlayers($match, $teamId, $count)
    {
        $outPlayers = $match->matchPlayers()
            ->where('team_id', $teamId)
            ->where('is_playing', false)
            ->where('is_substitute', false)
            ->orderBy('updated_at', 'asc')
            ->orderBy('id', 'asc') // same raid => same timestamp; slot id keeps it stable
            ->take($count)
            ->get();

        foreach ($outPlayers as $player) {
            $player->update([
                'is_playing' => true
                //, 'is_substitute' => false
            ]);
        }
    }

    /**
     * Who is on the mat and who is on the bench for both teams, taken from the match players as
     * loaded at the start of the request (before this raid's outs / revivals are applied).
     * Stored once per raid and never updated, so it stays a true record even after substitutions.
     *
     * [{"team_id": 5, "playing": [11, 12, ...], "substitutes": [18, 19]}, {"team_id": 7, ...}]
     */
    private function lineupSnapshot(GameMatch $match): array
    {
        return $match->teams->pluck('team_id')->map(function ($teamId) use ($match) {
            $players = $match->matchPlayers->where('team_id', $teamId);

            return [
                'team_id' => (int) $teamId,
                'playing' => $players->where('is_playing', true)->pluck('user_id')->map(fn($id) => (int) $id)->values()->all(),
                'substitutes' => $players->where('is_substitute', true)->pluck('user_id')->map(fn($id) => (int) $id)->values()->all(),
            ];
        })->values()->all();
    }
}
