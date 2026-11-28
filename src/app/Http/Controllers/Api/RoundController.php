<?php

namespace App\Http\Controllers\Api;

use App\Game\GameService;
use App\Game\RoundType;
use App\Http\Controllers\Controller;
use App\Http\Resources\GameResource;
use App\Models\Game;
use App\Models\GameRound;
use Closure;
use Illuminate\Support\Facades\Gate;

/**
 * Base of the per-game controllers: checks the owner, runs the action through GameService and returns the game.
 */
abstract class RoundController extends Controller
{
    public function __construct(protected readonly GameService $games) {}

    /**
     * @param  Closure(GameRound): void  $action
     */
    protected function act(Game $game, RoundType $type, Closure $action): GameResource
    {
        Gate::authorize('play', $game);

        return new GameResource($this->games->act($game, $type, $action));
    }
}
