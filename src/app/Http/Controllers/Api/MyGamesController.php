<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoundSetKind;
use App\Game\Rounds\Rounds;
use App\Http\Controllers\Controller;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The player's finished solo games, newest first, 10 a page, with the score of each round. */
class MyGamesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $max = Rounds::maxTotal();
        $keys = [];
        foreach (Rounds::all() as $handler) {
            $keys[$handler->game()->value] = $handler->key();
        }

        $page = $user->plays()
            ->with('playRounds.round:id,game')
            ->whereNotNull('finished_at')
            ->whereHas('roundSet', fn (Builder $q) => $q->where('kind', RoundSetKind::Solo))
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->paginate(10)
            ->through(function (Play $play) use ($max, $keys) {
                $rounds = array_fill_keys(array_values($keys), 0);
                foreach ($play->playRounds as $round) {
                    /** @var PlayRound $round */
                    $rounds[$keys[$round->round->game->value]] = $round->score;
                }

                return [
                    'id' => $play->id,
                    'score' => $play->total_score,
                    'max' => $max,
                    'finished_at' => $play->finished_at?->toIso8601String(),
                    'rounds' => $rounds,
                ];
            });

        return response()->json($page);
    }
}
