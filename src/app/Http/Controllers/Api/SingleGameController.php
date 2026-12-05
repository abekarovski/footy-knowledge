<?php

namespace App\Http\Controllers\Api;

use App\Game\GameService;
use App\Game\Rounds\Round;
use App\Game\Rounds\Rounds;
use App\Http\Controllers\Controller;
use App\Http\Requests\Game\StartSingleGameRequest;
use App\Http\Resources\GameResource;
use App\Models\Play;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Single plays: one game on its own (round set kind single). {key} is a round's API key; an unknown key is 404.
 * Playing, finishing and reporting go through the /api/games/{game} routes like a match. Best, history and the
 * leaderboard count finished single plays of that game only, never the rounds of a match. Best and history count the
 * caller's own plays, unranked ones too; the leaderboard counts ranked plays only.
 */
class SingleGameController extends Controller
{
    private const int HISTORY = 20;

    private const int BOARD = 20;

    public function __construct(private readonly GameService $games) {}

    public function store(StartSingleGameRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return (new GameResource($this->games->startSingle($user, $request->handler()->game())))->response()->setStatusCode(201);
    }

    public function current(Request $request, string $key): GameResource|JsonResponse
    {
        $handler = $this->handler($key);
        /** @var User $user */
        $user = $request->user();
        $game = $this->games->currentSingle($user, $handler->game());

        return $game ? new GameResource($game) : response()->json(['message' => 'No game in progress.'], 404);
    }

    /** The caller's played, best and average over finished single plays of the game, and the newest 20 of them. */
    public function show(Request $request, string $key): JsonResponse
    {
        $handler = $this->handler($key);
        /** @var User $user */
        $user = $request->user();
        $mine = fn (): Builder => Play::query()->where('user_id', $user->id)->singles($handler->game());

        $finished = $mine()->whereNotNull('finished_at');
        $played = $finished->count();
        $history = $mine()
            ->with('playRounds.round:id,game,payload')
            ->whereNotNull('finished_at')
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->limit(self::HISTORY)
            ->get()
            ->map(fn (Play $play) => [
                'id' => $play->id,
                'score' => $play->total_score,
                'max' => Rounds::maxOf($play),
                'finished_at' => $play->finished_at?->toIso8601String(),
            ]);

        return response()->json([
            'game' => $handler->key(),
            'max' => $handler->max(),
            'played' => $played,
            'best' => $played > 0 ? (int) $finished->max('total_score') : null,
            'average' => $played > 0 ? round((float) $finished->avg('total_score'), 1) : null,
            'in_progress' => $mine()->whereNull('finished_at')->exists(),
            'history' => $history,
        ], options: JSON_PRESERVE_ZERO_FRACTION);
    }

    /** The 20 best finished ranked single plays of the game, ties to the one finished first; `is_me` marks the caller's rows. */
    public function leaderboard(Request $request, string $key): JsonResponse
    {
        $handler = $this->handler($key);
        /** @var User $user */
        $user = $request->user();
        $rows = Play::query()
            ->with(['user:id,name', 'playRounds.round:id,game,payload'])
            ->whereNotNull('finished_at')
            ->where('ranked', true)
            ->singles($handler->game())
            ->orderByDesc('total_score')
            ->orderBy('finished_at')
            ->orderBy('id')
            ->limit(self::BOARD)
            ->get()
            ->values()
            ->map(fn (Play $play, int $i) => [
                'rank' => $i + 1,
                'game_id' => $play->id,
                'name' => $play->user->name,
                'score' => $play->total_score,
                'max' => Rounds::maxOf($play),
                'finished_at' => $play->finished_at?->toIso8601String(),
                'is_me' => $play->user_id === $user->id,
            ]);

        return response()->json(['data' => $rows]);
    }

    private function handler(string $key): Round
    {
        return Rounds::forKey($key) ?? abort(404);
    }
}
