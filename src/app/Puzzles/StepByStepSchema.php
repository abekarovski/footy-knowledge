<?php

namespace App\Puzzles;

use App\Enums\PuzzleEntityRole;

/** content {"steps": [7 strings, hardest first]}, solution {"answer": answer, "extra_aliases": [strings]}. */
class StepByStepSchema extends PuzzleSchema
{
    public const int STEPS = 7;

    public function rules(): array
    {
        return [
            'content' => ['required', 'array:steps'],
            ...$this->strings('content.steps', self::STEPS),
            'solution' => ['required', 'array:answer,extra_aliases'],
            ...$this->answer('solution.answer'),
            'solution.extra_aliases' => ['present', 'array', 'list'],
            'solution.extra_aliases.*' => ['required', 'string'],
        ];
    }

    public function entityLinks(array $solution): array
    {
        return $this->link($solution['answer'] ?? null, PuzzleEntityRole::Answer);
    }
}
