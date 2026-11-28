<?php

namespace App\Http\Controllers\Api;

use App\Game\Rounds\StepsRound;
use App\Game\RoundType;
use App\Http\Requests\Game\GuessRequest;
use App\Http\Resources\GameResource;
use App\Models\Game;
use App\Models\GameRound;

class StepsController extends RoundController
{
    public function next(Game $game, StepsRound $round): GameResource
    {
        return $this->act($game, RoundType::Steps, fn (GameRound $r) => $round->next($r));
    }

    public function guess(GuessRequest $request, Game $game, StepsRound $round): GameResource
    {
        $guess = (string) $request->validated('guess');

        return $this->act($game, RoundType::Steps, fn (GameRound $r) => $round->guess($r, $guess));
    }

    public function giveUp(Game $game, StepsRound $round): GameResource
    {
        return $this->act($game, RoundType::Steps, fn (GameRound $r) => $round->giveUp($r));
    }
}
