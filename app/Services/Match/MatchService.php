<?php

namespace App\Services\Match;

use App\Enums\EventType;
use App\Enums\MatchStatus;
use App\Http\Requests\Match\CreateMatchRequest;
use App\Http\Requests\Match\UpdateMatchTeamCourtRequest;
use App\Http\Requests\Match\UpdateMatchTeamPlayersRequest;
use App\Http\Requests\Match\UpdateMatchPlayerCardRequest;
use App\Http\Requests\Match\UpdateMatchPlayerSubstitutesRequest;
use App\Models\EventLog;
use App\Models\GameMatch;
use App\Models\MatchPlayer;
use App\Models\MatchTeam;
use App\Models\Raid;
use App\Models\RaidDefender;
use App\Models\RaidDefenderLineout;
use App\Models\RaidTackler;
use App\Models\TeamPlayer;
use Exception;
use Illuminate\Support\Facades\DB;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Services\Broadcast\BroadcastPublisher;
use App\Services\Scoreboard\ScoreboardServiceInterface;
use Illuminate\Support\Facades\Auth;

class MatchService implements MatchServiceInterface
{
    public function create(CreateMatchRequest $request)
    {
        $status = $request->filled('status')
            ? MatchStatus::from($request->status)
            : MatchStatus::UPCOMING;

        $match = GameMatch::create([
            'title' => $request->input('title'),
            'team_a_id' => $request->input('teams_a_id'),
            'team_b_id' => $request->input('teams_b_id'),
            'tournament_id' => $request->input('tournament_id'),
            'tournament_match_no' => $this->getTournamentMatchNo($request->input('tournament_id'), $request->input('tournament_match_no')),
            'start_date' => $request->input('start_date'),
            'start_time' => $request->input('start_time'),
            'end_time' => $request->input('end_time'),
            'venue' => $request->input('venue'),
            'ground_name' => $request->input('ground_name'),
            'organizer_phone' => $request->input('organizer_phone'),
            'organizer_email' => $request->input('organizer_email'),
            'status' => $status,
            'toss_winner_team_id' => $request->input('toss_winner_team_id'),
            'toss_decision' => $request->input('toss_decision'),
            'stage' => $request->input('stage'),
            'created_by' => $request->user()->id,
            'is_fixture' => $request->input('is_fixture') ?? false,
            'tournament_type' => $request->input('category'),
            'gender' => $request->input('gender'),
            'ground_type' => $request->input('ground_type'),
            'country' => $request->input('country'),
            'state' => $request->input('state'),
        ]);

        if ($request->getTeamA() && $request->getTeamB()) {

            foreach ([$request->getTeamA(), $request->getTeamB()] as $team) {
                MatchTeam::create([
                    'match_id' => $match->id,
                    'team_id' => $team['id'] ?? null,
                    'tshirt_color' => $team['tshirt_color'] ?? null,
                    'court_side' => $team['court_side'] ?? null,
                ]);

                $players = TeamPlayer::where('team_id', $team['id'])->get()->toArray();

                $i = 1;
                foreach ($players as $player) {
                    MatchPlayer::create([
                        'match_id'      => $match->id,
                        'team_id'       => $team['id'],
                        'user_id'       => $player['user_id'],
                        'is_captain'    => $player['is_captain'] ?? false,
                        'is_playing'    => $i <= 7 ? true : false,
                        'is_substitute' => $i > 7 ? true : false,
                        // original lineup, never changed by substitutions
                        'is_started'     => $i <= 7,
                        'is_substituted' => $i > 7,
                    ]);
                    $i++;
                }
            }
        }

        return $match->load('teams');
    }

    public function update(int $matchId, array $data)
    {

        $match = GameMatch::findOrFail($matchId);
        $previousStatus = $match->status;
        $status = $data['status'] ?? null;
        if ($status) {
            $status = MatchStatus::from($status);
        } else {
            $status = $match->status instanceof MatchStatus ? $match->status : MatchStatus::from($match->status);
        }
        $data['status'] = $status;

        // The API field is 'category'; the column is 'tournament_type'
        if (array_key_exists('category', $data)) {
            $data['tournament_type'] = $data['category'];
            unset($data['category']);
        }

        $isFixture = $data['is_fixture'] ?? $match->is_fixture;
        if ($isFixture) {
            $data['is_fixture'] = $isFixture;
        } else {
            if ($status == MatchStatus::UPCOMING->value) {
                $data['is_fixture'] = true;
            } else {
                $data['is_fixture'] = false;
            }
        }

        if (isset($data['tournament_match_no'])) {
            $data['tournament_match_no'] = $this->getTournamentMatchNo($match->tournament_id, $data['tournament_match_no']);
        }

        if ($status->value === MatchStatus::COMPLETED->value) {
            $scoreService = app(ScoreboardServiceInterface::class);
            $scoreboard = $scoreService->getMatchScoreboard($matchId);
            $teamBreakdowns = $scoreboard->teamBreakdowns ?? [];

            if (count($teamBreakdowns) >= 2) {
                $teamA = $teamBreakdowns[0];
                $teamB = $teamBreakdowns[1];

                if ($teamA->totalPoints > $teamB->totalPoints) {
                    $data['winner_team_id'] = $teamA->teamId;
                } elseif ($teamB->totalPoints > $teamA->totalPoints) {
                    $data['winner_team_id'] = $teamB->teamId;
                } else {
                    $data['winner_team_id'] = null; // Draw
                }
            } else {
                $data['winner_team_id'] = null;
            }
        } else {
            $data['winner_team_id'] = null;
        }

        $match->update($data);

        // Status may have moved into / out of live or completed
        app(MatchScoreSyncer::class)->sync($matchId);
        $match->refresh();

        if ($status->value !== $previousStatus) {
            app(BroadcastPublisher::class)->trigger($matchId, match (true) {
                $status === MatchStatus::COMPLETED => BroadcastPublisher::EVENT_ENDED,
                $previousStatus === MatchStatus::UPCOMING->value => BroadcastPublisher::EVENT_MATCH_STARTED,
                default => BroadcastPublisher::EVENT_STATUS,
            });
        }

        return $match->load('teams');
    }

    public function list(array $filters = []): LengthAwarePaginator
    {
        if (request()->get('all', false)) {
            $query = GameMatch::query();
        } else {
            $query = GameMatch::where('created_by', Auth::id());
        }

        if (strtolower(request()->get('status')) == 'live') {
            $query->whereIn('status', MatchStatus::isLive());
        } else if (strtolower(request()->get('status')) == MatchStatus::UPCOMING->value) {
            $query->where('status', MatchStatus::UPCOMING->value);
        } else if (strtolower(request()->get('status')) == MatchStatus::COMPLETED->value) {
            $query->where('status', MatchStatus::COMPLETED->value);
        }

        if (!empty($filters['tournament_id'])) {
            $query->where('tournament_id', $filters['tournament_id']);
        }

        if ($search = request()->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', '%' . $search . '%')
                    ->orWhere('venue', 'like', '%' . $search . '%')
                    ->orWhereHas('tournament', function ($tq) use ($search) {
                        $tq->where('name', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('teamA', function ($tq) use ($search) {
                        $tq->where('name', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('teamB', function ($tq) use ($search) {
                        $tq->where('name', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('teams.team', function ($tq) use ($search) {
                        $tq->where('name', 'like', '%' . $search . '%');
                    });
            });
        }

        $perPage = (int) request()->get('per_page', 15);
        $perPage = $perPage > 0 ? $perPage : 15;
        return $query->latest()->paginate($perPage);
    }

    public function detail(int $matchId)
    {
        return GameMatch::with(['teams', 'tournament'])->findOrFail($matchId);
    }

    public function delete(int $matchId)
    {
        return DB::transaction(function () use ($matchId) {
            $match = GameMatch::findOrFail($matchId);

            $raidIds = Raid::where('match_id', $matchId)->pluck('id');

            if ($raidIds->isNotEmpty()) {
                RaidDefender::whereIn('raid_id', $raidIds)->delete();
                RaidTackler::whereIn('raid_id', $raidIds)->delete();
                RaidDefenderLineout::whereIn('raid_id', $raidIds)->delete();
            }

            RaidDefenderLineout::where('match_id', $matchId)->delete();
            EventLog::where('match_id', $matchId)->delete();
            Raid::where('match_id', $matchId)->delete();
            MatchPlayer::where('match_id', $matchId)->delete();
            MatchTeam::where('match_id', $matchId)->delete();

            $match->delete();

            return true;
        });
    }

    public function toss(int $matchId, array $data)
    {
        $match = GameMatch::findOrFail($matchId);

        $match->update([
            'toss_winner_team_id' => $data['toss_winner_team_id'] ?? null,
            'toss_decision' => $data['toss_decision'] ?? null,
        ]);

        return $match;
    }

    public function updateTeamPlayers(UpdateMatchTeamPlayersRequest $request, int $matchId)
    {

        $match = GameMatch::findOrFail($matchId);

        // Original lineup (is_started / is_substituted) is chosen here until the match starts.
        // Once it has started, each player keeps the flags they had; a player added later gets neither.
        $status = $match->status instanceof MatchStatus ? $match->status : MatchStatus::tryFrom((string) $match->status);
        $lineupOpen = ($status === null || $status === MatchStatus::UPCOMING) && !$match->raids()->exists();
        $originalLineup = $lineupOpen ? collect() : MatchPlayer::where('match_id', $matchId)
            ->where('team_id', $request->getTeamId())
            ->get(['user_id', 'is_started', 'is_substituted'])
            ->keyBy('user_id');

        // delete existing players for this match + team
        MatchPlayer::where('match_id', $matchId)
            ->where('team_id', $request->getTeamId())
            ->delete();

        $team = ['id' => $request->getTeamId()];

        foreach ($request->getMainPlayers() as $playerId) {
            MatchPlayer::create([
                'match_id'      => $match->id,
                'team_id'       => $team['id'],
                'user_id'       => $playerId,
                'is_playing'    => true,
                'is_substitute' => false,
                'is_started'     => $lineupOpen ? true : (bool) $originalLineup->get($playerId)?->is_started,
                'is_substituted' => $lineupOpen ? false : (bool) $originalLineup->get($playerId)?->is_substituted,
            ]);
        }

        foreach ($request->getSubPlayers() as $playerId) {
            MatchPlayer::create([
                'match_id'      => $match->id,
                'team_id'       => $team['id'],
                'user_id'       => $playerId,
                'is_playing'    => false,
                'is_substitute' => true,
                'is_started'     => $lineupOpen ? false : (bool) $originalLineup->get($playerId)?->is_started,
                'is_substituted' => $lineupOpen ? true : (bool) $originalLineup->get($playerId)?->is_substituted,
            ]);
        }

        if ($request->getCaptainId()) {
            MatchPlayer::where('match_id', $matchId)
                ->where('team_id', $request->getTeamId())
                ->where('user_id', $request->getCaptainId())
                ->update(['is_captain' => true]);
        }

        $match->update([
            'is_fixture' => false,
        ]);

        app(BroadcastPublisher::class)->trigger($matchId, BroadcastPublisher::EVENT_LINEUP);

        return $match->load('matchPlayers');
    }

    public function updateTeamCourt(UpdateMatchTeamCourtRequest $request, int $matchId)
    {
        $matchTeam = MatchTeam::where('match_id', $matchId)
            ->where('team_id', $request->getTeamId())
            ->first();

        if ($matchTeam) {
            $matchTeam->update([
                'court_side' => $request->getCourtSide(),
            ]);
        }

        return GameMatch::with(['teams'])->findOrFail($matchId);
    }

    //deprecated - Helper method to add players to a match team
    protected function addPlayersToMatchTeam(int $matchId, int $teamId, array $players): void
    {
        foreach ($players as $player) {
            MatchPlayer::create([
                'match_id'      => $matchId,
                'team_id'       => $teamId,
                'user_id'       => $player['id'],
                'is_substitute' => $player['is_substitute'] ?? false,
                'is_playing'    => !($player['is_substitute'] ?? false),
            ]);
        }
    }

    public function swapPlayers(int $matchId, array $data): void
    {
        DB::transaction(function () use ($matchId, $data) {

            $matchPlayers = MatchPlayer::where('match_id', $matchId)
                ->where('team_id', $data['team_id'])
                ->get()
                ->keyBy('user_id');

            $inPlayer = $matchPlayers->get($data['in_player_id']);
            $outPlayer = $matchPlayers->get($data['out_player_id']);

            // Validation
            if (!$inPlayer || !$outPlayer) {
                throw new Exception('Players must belong to this match and team.');
            }

            if ($inPlayer->id === $outPlayer->id) {
                throw new Exception('in_player and out_player must be different.');
            }

            if ($inPlayer->is_playing) {
                throw new Exception('Selected in_player is already playing.');
            }

            // The out player may be on court OR out (waiting for revival).
            // The two players trade slots: the in player takes the out player's exact state
            // (on court, or their place in the revival order: 1,2,3 out, 1 replaced by 4 => 4,2,3)
            // and the out player takes the in player's place (e.g. the bench).
            MatchPlayer::swapSlots($outPlayer, $inPlayer);
        });

        app(BroadcastPublisher::class)->trigger($matchId, BroadcastPublisher::EVENT_SUBSTITUTION);
    }

    public function updateCard(UpdateMatchPlayerCardRequest $request, int $matchId)
    {
        $teamId = $request->input('team_id');
        $userId = $request->input('player_id');
        $summary = $cardType = "";

        $matchPlayer = MatchPlayer::where('match_id', $matchId)
            ->where('team_id', $teamId)
            ->where('user_id', $userId)
            ->firstOrFail();

        if ($request->has('green_card')) {
            $matchPlayer->green_card = $request->input('green_card');
            $summary = "Green card to player";
            $cardType = "green_card";
        }

        if ($request->has('red_card')) {
            $matchPlayer->red_card = $request->input('red_card');
            $summary = "Red card to player";
            $cardType = "red_card";
        }

        if ($request->has('yellow_card')) {
            $matchPlayer->yellow_card = $request->input('yellow_card');
            $summary = "Yellow card to player";
            $cardType = "yellow_card";
        }

        $matchPlayer->save();

        EventLog::create([
            'match_id' => $matchId,
            'user_id' => $userId,
            'type' => 'card',
            'team_id' => $teamId,
            'summary' => $summary,
            'card_type' => $cardType
        ]);

        app(BroadcastPublisher::class)->trigger($matchId, BroadcastPublisher::EVENT_CARD);

        return GameMatch::with(['teams'])->findOrFail($matchId);
    }

    protected function getTournamentMatchNo(int|null $tournamentId, int|null $matchNo): int|null
    {
        if ($tournamentId == null) {
            return null;
        }
        if (isset($matchNo) && !empty($matchNo)) {
            return $matchNo;
        }
        return GameMatch::where('tournament_id', $tournamentId)
            ->max('tournament_match_no') + 1;
    }

    public function summary(int $matchId)
    {
        $scoreboardService = app(ScoreboardServiceInterface::class);

        $firstHalf = $scoreboardService->getMatchScoreboard($matchId, 1);
        $secondHalf = $scoreboardService->getMatchScoreboard($matchId, 2);
        $allTime = $scoreboardService->getMatchScoreboard($matchId);

        return [
            'first_half' => $firstHalf->teamBreakdowns,
            'second_half' => $secondHalf->teamBreakdowns,
            'all_time' => $allTime->teamBreakdowns,
        ];
    }

    public function scorecard(int $matchId)
    {
        $scoreboardService = app(ScoreboardServiceInterface::class);
        $scoreboard = $scoreboardService->getMatchScoreboard($matchId);
        return $scoreboard->playerStats;
    }

    public function playByPlay(int $matchId)
    {
        $logs = EventLog::with('raid')
            ->where('match_id', $matchId)
            ->orderByDesc('id')
            ->get();

        return $logs;
    }

    public function bestPerformance(int $matchId)
    {
        $allPlayersData = $this->scorecard($matchId);

        $players = collect($allPlayersData);
        
        // Best Raider: sort by raidPoints DESC, then by Raid Strike Rate DESC as tiebreaker
        // Raid Strike Rate = (raidPoints + bonusPoints) / totalRaids
        $bestRaider = $players->sortBy(function ($player) {
            $raidPoints = $player->raidPoints ?? 0;
            $bonusPoints = $player->bonusPoints ?? 0;
            $totalRaids = $player->totalRaids ?? 0;
            $strikeRate = $totalRaids > 0 ? ($raidPoints + $bonusPoints) / $totalRaids : 0;

            // Negative for descending sort: primary by raidPoints, secondary by strikeRate
            return [-$raidPoints, -$strikeRate];
        })->first();

        $bestDefender = $players->sortByDesc('tacklePoints')->first();

        // MVP Score = Raid Points + (Tackle Points × 2) + Successful Raids + Successful Tackles − Unsuccessful Raids − Unsuccessful Tackles
        $mvp = $players->sortBy(function ($player) {
            $raidPoints = $player->raidPoints ?? 0;
            $tacklePoints = $player->tacklePoints ?? 0;
            $successfulRaids = $player->successfulRaids ?? 0;
            $successfulTackles = $player->successfulTackles ?? 0;
            $unsuccessfulRaids = $player->unsuccessfulRaids ?? 0;
            $unsuccessfulTackles = $player->unsuccessfulTackles ?? 0;

            $mvpScore = $raidPoints + ($tacklePoints * 2) + $successfulRaids + $successfulTackles - $unsuccessfulRaids - $unsuccessfulTackles;

            return -$mvpScore;
        })->first();

        return [
            'bestRaider' => $bestRaider,
            'bestDefender' => $bestDefender,
            'mvp' => $mvp,
        ];
    }

    public function playerStats(int $matchId, int $playerId)
    {
        $scoreboardService = app(ScoreboardServiceInterface::class);
        $match = GameMatch::with(['raids.defenders', 'raids.tacklers'])->findOrFail($matchId);
        $matchPlayer = MatchPlayer::where('match_id', $matchId)
            ->where('user_id', $playerId)
            ->firstOrFail();

        return $scoreboardService->getMatchPlayerStats($match, $matchPlayer);
    }

    public function updateSubstitutes(UpdateMatchPlayerSubstitutesRequest $request, int $matchId)
    {
        DB::transaction(function () use ($request, $matchId) {
            $rows = $request->getSubPlayers();
            $players = MatchPlayer::where('match_id', $matchId)
                ->whereIn('user_id', array_column($rows, 'id'))
                ->get()
                ->keyBy(fn($mp) => (int) $mp->user_id);

            // Only players whose bench status actually changes.
            $outgoing = $incoming = [];
            foreach ($rows as $row) {
                $mp = $players->get((int) $row['id']);
                if (!$mp) {
                    continue;
                }
                $toBench = (bool) ($row['is_substitute'] ?? false);
                if ($toBench && !$mp->is_substitute) {
                    $outgoing[] = $mp;
                } elseif (!$toBench && $mp->is_substitute) {
                    $incoming[] = $mp;
                }
            }

            $payload = [];

            // Pair each outgoing player with the next incoming player of the same team
            // (request order). The incoming player takes over the outgoing player's slot:
            // on court if they were on court, or their exact place in the revival order if out.
            foreach ($outgoing as $out) {
                $key = array_search($out->team_id, array_map(fn($mp) => $mp->team_id, $incoming), false);
                if ($key === false) {
                    // No replacement given: just bench them.
                    $out->update(['is_playing' => false, 'is_substitute' => true]);
                    $payload[] = ['id' => (int) $out->user_id, 'is_substitute' => true];
                    continue;
                }

                $in = $incoming[$key];
                array_splice($incoming, $key, 1);

                MatchPlayer::swapSlots($out, $in);
                $payload[] = ['id' => (int) $out->user_id, 'is_substitute' => true, 'slot_with' => (int) $in->user_id];
                $payload[] = ['id' => (int) $in->user_id, 'is_substitute' => false];
            }

            // Incoming players with no one going out: straight onto the court (previous behaviour).
            foreach ($incoming as $in) {
                $in->update(['is_playing' => true, 'is_substitute' => false]);
                $payload[] = ['id' => (int) $in->user_id, 'is_substitute' => false];
            }

            EventLog::create([
                'match_id' => $matchId,
                'type' => EventType::UPDATE_SUBSTITUTES->value,
                'summary' => "Players substituted",
                'payload' => $payload,
            ]);
        });

        app(BroadcastPublisher::class)->trigger($matchId, BroadcastPublisher::EVENT_SUBSTITUTION);

        return $this->detail($matchId);
    }
}
