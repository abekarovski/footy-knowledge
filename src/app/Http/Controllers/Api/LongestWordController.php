<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Game\Rounds\LongestWordCheck;
use App\Game\Rounds\LongestWordRound;
use App\Http\Requests\Game\AcceptWordRequest;
use App\Http\Requests\Game\CheckWordRequest;
use App\Http\Requests\Game\SubmitWordRequest;
use App\Http\Resources\GameResource;
use App\Models\Play;
use App\Models\PlayRound;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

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

    /**
     * Read only: answers whether the word is on the board and in the list, and changes nothing.
     */
    public function check(CheckWordRequest $request, Play $game, LongestWordCheck $check): JsonResponse
    {
        Gate::authorize('play', $game);

        return response()->json($check->check($game, $request->validated('word')));
    }
}
