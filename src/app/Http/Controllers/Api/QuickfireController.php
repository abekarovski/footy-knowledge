<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Game\Rounds\QuickfireRound;
use App\Http\Requests\Game\QuickfireAnswerRequest;
use App\Http\Resources\GameResource;
use App\Models\Play;
use App\Models\PlayRound;

class QuickfireController extends RoundController
{
    public function start(Play $game): GameResource
    {
        return $this->begin($game, Game::Quickfire);
    }

    public function answer(QuickfireAnswerRequest $request, Play $game, QuickfireRound $round): GameResource
    {
        $index = (int) $request->validated('index');
        $option = $request->validated('option');
        $option = $option === null ? null : (int) $option;

        return $this->act($game, Game::Quickfire, fn (PlayRound $r) => $round->answer($r, $index, $option));
    }
}
