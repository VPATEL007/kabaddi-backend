<?php
namespace App\DTO;

use App\Models\MatchPlayer;
use App\DTO\User\UserResponseDTO;
use App\Services\Match\MatchServiceInterface;

class MatchPlayerResponseDTO
{
    public static function fromModel(MatchPlayer $mp): array
    {
        $userData = UserResponseDTO::fromModel($mp->user);
        $matchService = app(MatchServiceInterface::class);
        $playerStats = $matchService->playerStats($mp->match_id, $mp->user_id);

        return array_merge($userData, [
            ...$playerStats,
            'is_playing' => $mp->is_playing,
            'is_substitute' => $mp->is_substitute,
            'is_started' => $mp->is_started,
            'is_substituted' => $mp->is_substituted,
            'is_captain' => $mp->is_captain,
            'match_player_id' => $mp->id ?? null,
            'green_card' => $mp->green_card,
            'yellow_card' => $mp->yellow_card,
            'red_card' => $mp->red_card,
        ]);
    }

    public static function collection($players): array
    {
        return collect($players)
            ->map(fn ($mp) => self::fromModel($mp))
            ->values()
            ->toArray();
    }
}
