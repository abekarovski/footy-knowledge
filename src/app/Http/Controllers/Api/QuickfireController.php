<?php

namespace App\Http\Controllers\Api;

use App\Game\Rounds\QuickfireRound;
use App\Game\RoundType;
use App\Http\Requests\Game\QuickfireAnswerRequest;
use App\Http\Resources\GameResource;
use App\Models\Game;
use App\Models\GameRound;

class QuickfireController extends RoundController
{
    public function answer(QuickfireAnswerRequest $request, Game $game, QuickfireRound $round): GameResource
    {
        $index = (int) $request->validated('index');
        $option = $request->validated('option');
        $option = $option === null ? null : (int) $option;

        return $this->act($game, RoundType::Quickfire, fn (GameRound $r) => $round->answer($r, $index, $option));
    }
}
