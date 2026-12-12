<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

class Tournament extends Model
{
    protected $fillable = [
        'name',
        'gender',
        'type',
        'age_group',
        'banner',
        'organizer_name',
        'organizer_phone',
        'organizer_email',
        'ground',
        'city',
        'country',
        'state',
        'start_date',
        'end_date',
        'category',
        'status',
        'created_by',
        'qr_code',
        'ground_type'
    ];

    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_LIVE = 'live';
    public const STATUS_COMPLETED = 'completed';

    /** Date formats the app sends start_date / end_date in, tried in order. */
    private const DATE_FORMATS = ['F j, Y', 'M j, Y', 'Y-m-d', 'd-m-Y', 'd/m/Y', 'j F Y', 'j M Y'];

    protected static function booted(): void
    {
        // starts_on / ends_on: the text dates as real DATE values, used for status and filters.
        static::saving(function (self $tournament) {
            $tournament->starts_on = self::parseDay($tournament->start_date);
            $tournament->ends_on = self::parseDay($tournament->end_date);
        });
    }

    /** Today's date (Y-m-d) in the tournament timezone. */
    public static function today(): string
    {
        return now(config('app.tournament_timezone', 'Asia/Kolkata'))->toDateString();
    }

    /** "December 12, 2026", "2026-12-12", "12-12-2026" ... => "2026-12-12"; null when not a date. */
    public static function parseDay(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        foreach (self::DATE_FORMATS as $format) {
            try {
                $date = Carbon::createFromFormat('!' . $format, $value);
            } catch (Throwable) {
                continue;
            }
            if ($date && $date->format($format) === $value) {
                return $date->toDateString();
            }
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Status always follows the dates (in the tournament timezone):
     * before the start date => upcoming, start date through 23:59 of the end date => live,
     * from the day after the end date => completed.
     * Without a usable start date, the stored value is returned.
     */
    public function getStatusAttribute($stored): ?string
    {
        $start = $this->starts_on ?? self::parseDay($this->start_date);
        $end = $this->ends_on ?? self::parseDay($this->end_date);
        $today = self::today();

        if ($end && $today > $end) {
            return self::STATUS_COMPLETED;
        }
        if ($start && $today < $start) {
            return self::STATUS_UPCOMING;
        }
        if ($start) {
            return self::STATUS_LIVE;
        }

        return $stored;
    }

    public function teams()
    {
        return $this->belongsToMany(Team::class, 'tournament_teams');
    }

    public function matches()
    {
        return $this->hasMany(GameMatch::class, 'tournament_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
