<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoundSetKind;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Games played, best score and average score over the player's finished solo games. */
class MeStatsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $finished = $user->plays()
            ->whereNotNull('finished_at')
            ->whereHas('roundSet', fn (Builder $q) => $q->where('kind', RoundSetKind::Solo));
        $played = $finished->count();

        return response()->json([
            'played' => $played,
            'best' => $played > 0 ? (int) $finished->max('total_score') : null,
            'average' => $played > 0 ? round((float) $finished->avg('total_score'), 1) : null,
        ], options: JSON_PRESERVE_ZERO_FRACTION);
    }
}
