<?php

namespace App\Http\Controllers\Api;

use App\Game\GameService;
use App\Http\Controllers\Controller;
use App\Http\Resources\GameResource;
use App\Models\Game;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class GameController extends Controller
{
    public function __construct(private readonly GameService $games) {}

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return (new GameResource($this->games->start($user)))->response()->setStatusCode(201);
    }

    public function current(Request $request): GameResource|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $game = $this->games->current($user);

        return $game ? new GameResource($game) : response()->json(['message' => 'No game in progress.'], 404);
    }

    public function show(Game $game): GameResource
    {
        Gate::authorize('view', $game);

        return new GameResource($this->games->refresh($game));
    }

    public function finish(Game $game): GameResource
    {
        Gate::authorize('play', $game);

        return new GameResource($this->games->finish($game));
    }
}
