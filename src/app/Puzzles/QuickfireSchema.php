<?php

namespace App\Puzzles;

/** content {"question", "options": [4 distinct strings]}, solution {"answer_index": 0-3}. */
class QuickfireSchema extends PuzzleSchema
{
    public const int OPTIONS = 4;

    public function rules(): array
    {
        return [
            'content' => ['required', 'array:question,options'],
            'content.question' => ['required', 'string', 'max:255'],
            ...$this->strings('content.options', self::OPTIONS),
            'content.options.*' => ['required', 'string', 'distinct'],
            'solution' => ['required', 'array:answer_index'],
            'solution.answer_index' => ['required', 'integer', 'between:0,'.(self::OPTIONS - 1)],
        ];
    }
}
