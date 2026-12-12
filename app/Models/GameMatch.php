<?php

namespace App\Models;

use App\Enums\MatchStatus;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class GameMatch extends Model
{
    protected $table = 'matches';

    protected $fillable = [
        'title',
        'tournament_id',
        'tournament_match_no',
        'team_a_id',
        'team_b_id',
        'start_date',
        'start_time',
        'end_time',
        'venue',
        'ground_name',
        'organizer_phone',
        'organizer_email',
        'toss_winner_team_id',
        'toss_decision',
        'status',
        'created_by',
        'winner_team_id',
        'stage',
        'is_fixture',
        'tournament_type',
        'gender',
        'ground_type',
        'country',
        'state',
    ];

    protected $casts = [
        'status' => MatchStatus::class,
        'is_fixture' => 'boolean',
        'team_a_score' => 'integer',
        'team_b_score' => 'integer',
    ];

    public function teams()
    {
        return $this->hasMany(MatchTeam::class, 'match_id')->with('team');
    }

    public function tournament()
    {
        return $this->belongsTo(Tournament::class, 'tournament_id');
    }

    public function teamA()
    {
        return $this->belongsTo(Team::class, 'team_a_id');
    }

    public function teamB()
    {
        return $this->belongsTo(Team::class, 'team_b_id');
    }

    public function players()
    {
        return $this->hasMany(MatchPlayer::class, 'match_id');
    }

    public function raids()
    {
        return $this->hasMany(Raid::class, 'match_id');
    }

    public function matchPlayers()
    {
        return $this->hasMany(MatchPlayer::class, 'match_id');
    }

    public function events()
    {
        return $this->hasMany(EventLog::class, 'match_id');
    }

    protected function status(): Attribute
    {
        return Attribute::make(
            get: fn($value) => $value instanceof MatchStatus
                ? $value->value
                : $value
        );
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Half the match is in now: 2 once the status is second_half or any raid was in the 2nd half.
     */
    public function currentHalf(): int
    {
        // 'status' is cast to MatchStatus, so compare against the enum (string kept for un-cast values)
        $status = $this->status instanceof MatchStatus ? $this->status : MatchStatus::tryFrom((string) $this->status);

        if ($status === MatchStatus::SECOND_HALF) {
            return 2;
        }

        return max(1, (int) $this->raids()->max('half'));
    }

    /**
     * Consecutive empty raids by this team in the CURRENT half (do-or-die counter).
     * Each half is a fresh start, so this is 0 at the start of the 2nd half.
     */
    public function getEmptyRaidsCount(int $teamId): int
    {
        $latestRaid = $this->raids()
            ->where('raid_team_id', $teamId)
            ->where('half', $this->currentHalf())
            ->orderByDesc('raid_number')
            ->first();

        // The Raid model's 'empty_raids' accessor counts consecutive empty raids up to that raid, within its half
        return $latestRaid ? $latestRaid->empty_raids : 0;
    }
}
