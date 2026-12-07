<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Game\GameService;
use App\Http\Controllers\Controller;
use App\Http\Resources\GameResource;
use App\Models\Play;
use App\Models\PlayRound;
use Closure;
use Illuminate\Support\Facades\Gate;

/**
 * Base of the per-game controllers: checks the owner, runs the action through GameService and returns the game.
 */
abstract class RoundController extends Controller
{
    public function __construct(protected readonly GameService $games) {}

    /**
     * @param  Closure(PlayRound): void  $action
     */
    protected function act(Play $game, Game $type, Closure $action): GameResource
    {
        Gate::authorize('play', $game);

        return new GameResource($this->games->act($game, $type, $action));
    }

    /** Starts the round's clock (the action does nothing: GameService::act() begins it). */
    protected function begin(Play $game, Game $type): GameResource
    {
        return $this->act($game, $type, static function (PlayRound $r): void {});
    }
}
