<?php

namespace App\Http\Requests\Game;

use App\Game\Rounds\Round;
use App\Game\Rounds\Rounds;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LogicException;

/** Starts a single play: game is a round's API key (longest_word, connections, quickfire, steps, associations). */
class StartSingleGameRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'game' => ['required', 'string', Rule::in(array_map(fn (Round $r) => $r->key(), Rounds::all()))],
        ];
    }

    /** The handler of the chosen game. */
    public function handler(): Round
    {
        return Rounds::forKey((string) $this->validated('game')) ?? throw new LogicException('The game is validated first.');
    }
}
