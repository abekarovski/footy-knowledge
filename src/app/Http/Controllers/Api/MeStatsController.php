<?php

namespace App\Http\Controllers\Api;

use App\Game\PlayerStats;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Games played, best score and average score over the player's finished matches, the accuracy per game (single plays
 * count there too), the histogram of the match totals and the percentile of the best one.
 */
class MeStatsController extends Controller
{
    public function __invoke(Request $request, PlayerStats $stats): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $finished = $user->plays()->whereNotNull('finished_at')->matches();
        $played = $finished->count();
        $best = $played > 0 ? (int) $finished->max('total_score') : null;

        return response()->json([
            'played' => $played,
            'best' => $best,
            'average' => $played > 0 ? round((float) $finished->avg('total_score'), 1) : null,
            'per_game' => $stats->perGame($user),
            'histogram' => $stats->histogram($user),
            'percentile' => $stats->percentile($best),
        ], options: JSON_PRESERVE_ZERO_FRACTION);
    }
}
