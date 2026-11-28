<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Game\Rounds\LongestWordRound;
use App\Http\Requests\Game\AcceptWordRequest;
use App\Http\Requests\Game\SubmitWordRequest;
use App\Http\Resources\GameResource;
use App\Models\Play;
use App\Models\PlayRound;

class LongestWordController extends RoundController
{
    public function stop(Play $game, LongestWordRound $round): GameResource
    {
        return $this->act($game, Game::LongestWord, fn (PlayRound $r) => $round->stop($r));
    }

    public function submit(SubmitWordRequest $request, Play $game, LongestWordRound $round): GameResource
    {
        $word = $request->validated('word');

        return $this->act($game, Game::LongestWord, fn (PlayRound $r) => $round->submit($r, $word));
    }

    public function accept(AcceptWordRequest $request, Play $game, LongestWordRound $round): GameResource
    {
        $accept = $request->boolean('accept');

        return $this->act($game, Game::LongestWord, fn (PlayRound $r) => $round->accept($r, $accept));
    }
}
