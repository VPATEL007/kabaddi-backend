<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Laravel\Passport\HasApiTokens;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;


class User extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'fullname',
        'jersey_no',
        'dob',
        'role',
        'positions',
        'phone',
        'state',
        'city',
        'country',
        'photo',
        'fcm_token',
        'bio',
        'qr_code'
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'positions' => 'array',
        ];
    }

    /** Roles a user can pick. The column default is lowercase 'all-rounder', so that value means "not picked yet". */
    public const ROLES = ['Raider', 'Defender', 'All-Rounder'];

    /** False until the user has saved Create Profile with a full name and a role (API field: is_new). */
    public function hasCompletedProfile(): bool
    {
        return filled($this->fullname) && in_array($this->role, self::ROLES, true);
    }

    public function teams()
    {
        return $this->belongsToMany(Team::class, 'team_user');
    }

    public function matchPlayers()
    {
        return $this->hasMany(MatchPlayer::class, 'player_id');
    }
}
