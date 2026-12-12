<?php

namespace App\Http\Requests\Match;

use App\Enums\MatchStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

class UpdateMatchRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => 'nullable|string|max:255',
            'start_date' => 'nullable|date',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i',
            'venue' => 'nullable',
            'ground_name' => 'nullable',
            'organizer_phone' => 'nullable',
            'organizer_email' => 'nullable',
            'status' => ['nullable', new Enum(MatchStatus::class)],
            'toss_winner_team_id' => 'nullable|exists:teams,id',
            'toss_decision' => 'nullable|string',
            'tournament_match_no' => 'nullable|integer',
            'stage' => 'nullable|string|in:League Match,Knockout Match,Quarterfinal,Semi Final,Final',
            'is_fixture' => 'nullable|boolean',
            'category' => 'nullable|string|max:100', // stored as matches.tournament_type
            'gender' => 'nullable|string|max:50',
            'ground_type' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
        ];
    }
}
