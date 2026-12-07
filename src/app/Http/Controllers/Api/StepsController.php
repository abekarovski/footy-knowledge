<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Game\Rounds\StepsRound;
use App\Http\Requests\Game\GuessRequest;
use App\Http\Resources\GameResource;
use App\Models\Play;
use App\Models\PlayRound;

class StepsController extends RoundController
{
    public function start(Play $game): GameResource
    {
        return $this->begin($game, Game::StepByStep);
    }

    public function next(Play $game, StepsRound $round): GameResource
    {
        return $this->act($game, Game::StepByStep, fn (PlayRound $r) => $round->next($r));
    }

    public function guess(GuessRequest $request, Play $game, StepsRound $round): GameResource
    {
        $guess = (string) $request->validated('guess');

        return $this->act($game, Game::StepByStep, fn (PlayRound $r) => $round->guess($r, $guess));
    }

    public function giveUp(Play $game, StepsRound $round): GameResource
    {
        return $this->act($game, Game::StepByStep, fn (PlayRound $r) => $round->giveUp($r));
    }
}
