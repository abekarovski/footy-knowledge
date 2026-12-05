<?php

namespace App\Http\Controllers\Api;

use App\Game\PlayerStats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Versus\VersusStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Games played, best score and average score over the player's finished matches, the accuracy per game (single plays
 * count there too), the histogram of the match totals, the percentile of the best one, the points scored in the
 * matches, the totals of the battles with their win rate, plays, best and average per game over the matches and the
 * outcomes of the last battles.
 */
class MeStatsController extends Controller
{
    public function __invoke(Request $request, PlayerStats $stats, VersusStats $versus): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $finished = $user->plays()->whereNotNull('finished_at')->matches();
        $played = $finished->count();
        $best = $played > 0 ? (int) $finished->max('total_score') : null;
        $battles = $versus->totals($user);

        return response()->json([
            'played' => $played,
            'best' => $best,
            'average' => $played > 0 ? round((float) $finished->avg('total_score'), 1) : null,
            'per_game' => $stats->perGame($user),
            'histogram' => $stats->histogram($user),
            'percentile' => $stats->percentile($best),
            'points' => (int) $finished->sum('total_score'),
            'versus' => [
                'played' => $battles['played'],
                'won' => $battles['won'],
                'drawn' => $battles['drawn'],
                'lost' => $battles['lost'],
                'win_rate' => $battles['played'] > 0 ? (int) round($battles['won'] * 100 / $battles['played']) : null,
                'points' => $battles['points'],
            ],
            'games' => $stats->games($user),
            'form' => $versus->form($user),
        ], options: JSON_PRESERVE_ZERO_FRACTION);
    }
}
