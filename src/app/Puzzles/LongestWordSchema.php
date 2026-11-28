<?php

namespace App\Puzzles;

/** Optional curated letter set: content {"letters": [12 single A-Z letters]}, solution {"best_word"}. */
class LongestWordSchema extends PuzzleSchema
{
    public const int LETTERS = 12;

    public function rules(): array
    {
        return [
            'content' => ['required', 'array:letters'],
            ...$this->strings('content.letters', self::LETTERS),
            'content.letters.*' => ['required', 'string', 'regex:/^[A-Z]$/'],
            'solution' => ['required', 'array:best_word'],
            'solution.best_word' => ['required', 'string', 'regex:/^[A-Z]{2,12}$/'],
        ];
    }
}
