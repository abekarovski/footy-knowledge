<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Versus\VersusStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Battles played, won, drawn and lost, and the points scored in them, over the player's finished battles. A forfeit
 * and a reconnect timeout are a loss for the player who left; an abandoned battle counts in none of them.
 */
class MeVersusStatsController extends Controller
{
    public function __invoke(Request $request, VersusStats $stats): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($stats->totals($user));
    }
}
