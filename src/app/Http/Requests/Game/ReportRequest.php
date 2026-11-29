<?php

namespace App\Http\Requests\Game;

use App\Enums\Game;
use App\Game\Rounds\Round;
use App\Game\Rounds\Rounds;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * "Report a problem": round is a round's API key; target is q:<n> for a Quickfire question, word:<WORD> for the
 * Longest Word word on screen (word:- when there is none), round for the other rounds. Only the format is checked
 * here; whether the word is on the player's screen is checked by ReportController after the game is found, so
 * another player's game answers 404 whatever the word.
 */
class ReportRequest extends FormRequest
{
    public const string DOES_NOT_FIT = 'This report does not fit the round.';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'round' => ['required', 'string', Rule::in(array_map(fn (Round $r) => $r->key(), Rounds::all()))],
            'target' => ['required', 'string', 'max:50', function (string $attribute, mixed $value, Closure $fail) {
                if (is_string($value) && ! $this->fits($value)) {
                    $fail(self::DOES_NOT_FIT);
                }
            }],
            'note' => ['required', 'string', 'max:500'],
        ];
    }

    public function game(): Game
    {
        return $this->roundGame() ?? throw new LogicException('The round is validated first.');
    }

    /** The round_puzzles position the report is about: the Quickfire question, else the round's one puzzle. */
    public function position(): int
    {
        return preg_match('/^q:(\d+)$/', $this->targetValue(), $m) === 1 ? (int) $m[1] : 1;
    }

    /** The Longest Word word the report is about, or "-" without one. */
    public function word(): string
    {
        return mb_substr($this->targetValue(), mb_strlen('word:'));
    }

    private function fits(string $target): bool
    {
        return match ($this->roundGame()) {
            null => true,
            Game::Quickfire => preg_match('/^q:([1-9]\d*)$/', $target, $m) === 1
                && (int) $m[1] <= (int) config('game.quickfire.questions'),
            Game::LongestWord => preg_match('/^word:([A-Z]+|-)$/', $target) === 1,
            default => $target === 'round',
        };
    }

    private function roundGame(): ?Game
    {
        foreach (Rounds::all() as $handler) {
            if ($handler->key() === $this->input('round')) {
                return $handler->game();
            }
        }

        return null;
    }

    private function targetValue(): string
    {
        return (string) $this->validated('target');
    }
}
