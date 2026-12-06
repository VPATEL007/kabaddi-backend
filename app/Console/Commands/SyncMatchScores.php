<?php

namespace App\Console\Commands;

use App\Enums\MatchStatus;
use App\Models\GameMatch;
use App\Services\Match\MatchScoreSyncer;
use Illuminate\Console\Command;

/**
 * php artisan matches:sync-scores            (all live and completed matches)
 * php artisan matches:sync-scores --match=12 (one match)
 *
 * One-off backfill after adding team_a_score / team_b_score; new changes are synced automatically.
 */
class SyncMatchScores extends Command
{
    protected $signature = 'matches:sync-scores {--match=* : Only these match ids}';

    protected $description = 'Recalculate and store team_a_score / team_b_score for live and completed matches';

    public function handle(MatchScoreSyncer $syncer): int
    {
        $query = GameMatch::query()->select('id');

        if ($ids = $this->option('match')) {
            $query->whereIn('id', $ids);
        } else {
            $query->whereIn('status', [...MatchStatus::isLive(), MatchStatus::COMPLETED->value]);
        }

        $count = 0;
        $query->orderBy('id')->chunkById(100, function ($matches) use ($syncer, &$count) {
            foreach ($matches as $match) {
                $syncer->sync($match->id);
                $count++;
            }
        });

        $this->info("Synced scores for {$count} match(es).");

        return self::SUCCESS;
    }
}
