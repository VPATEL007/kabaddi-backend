<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Raid extends Model
{
    protected $fillable = [
        'match_id',
        'raid_number',
        'half',
        'raid_team_id',
        'raider_id',
        'outcome',
        'bonus_point',
        'super_raid',
        'super_tackle',
        'raider_lineout',
        'all_out',
        'is_do_or_die',
        'state_snapshot',
        'lineup_snapshot',
    ];

    protected $casts = [
        'bonus_point' => 'boolean',
        'super_raid' => 'boolean',
        'super_tackle' => 'boolean',
        'raider_lineout' => 'boolean',
        'all_out' => 'boolean',
        'is_do_or_die' => 'boolean',
        'raid_number' => 'integer',
        'state_snapshot' => 'array',
        'lineup_snapshot' => 'array',
    ];

    public function defenders()
    {
        return $this->hasMany(RaidDefender::class);
    }

    public function tacklers()
    {
        return $this->hasOne(RaidTackler::class);
    }

    public function defenderLineouts()
    {
        return $this->hasMany(RaidDefenderLineout::class);
    }

    public function eventLog()
    {
        return $this->hasOne(EventLog::class);
    }

    // Accessor for emptyRaids attribute:
    // consecutive empty raids by this raid's team, up to and including this raid, in the SAME half.
    // Each half is a fresh start for the do-or-die count.
    public function getEmptyRaidsAttribute()
    {
        $raids = self::where('match_id', $this->match_id)
            ->where('raid_team_id', $this->raid_team_id)
            ->where('half', $this->half)
            ->where('raid_number', '<=', $this->raid_number)
            ->orderByDesc('raid_number')
            ->get(['id', 'outcome']);

        $count = 0;
        foreach ($raids as $raid) {
            if ($raid->outcome === 'empty') {
                $count++;
            } else {
                break;
            }
        }
        return $count;
    }

}
