<?php

namespace App\Http\Controllers\Api;

use App\Game\Rounds\LongestWordRound;
use App\Game\RoundType;
use App\Http\Requests\Game\AcceptWordRequest;
use App\Http\Requests\Game\SubmitWordRequest;
use App\Http\Resources\GameResource;
use App\Models\Game;
use App\Models\GameRound;

class LongestWordController extends RoundController
{
    public function stop(Game $game, LongestWordRound $round): GameResource
    {
        return $this->act($game, RoundType::LongestWord, fn (GameRound $r) => $round->stop($r));
    }

    public function submit(SubmitWordRequest $request, Game $game, LongestWordRound $round): GameResource
    {
        $word = $request->validated('word');

        return $this->act($game, RoundType::LongestWord, fn (GameRound $r) => $round->submit($r, $word));
    }

    public function accept(AcceptWordRequest $request, Game $game, LongestWordRound $round): GameResource
    {
        $accept = $request->boolean('accept');

        return $this->act($game, RoundType::LongestWord, fn (GameRound $r) => $round->accept($r, $accept));
    }
}
