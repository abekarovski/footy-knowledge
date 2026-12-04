<?php

namespace App\Puzzles;

use App\Enums\EntityKind;
use App\Enums\Game;
use App\Models\Puzzle;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validates a puzzle's content and solution against its game's schema, its context against
 * PuzzleSchema::CONTEXT_KINDS, its difficulty (1 to 3) and its tags (a list of distinct Wikidata QIDs); runs on every
 * save.
 */
class PuzzleValidator
{
    /**
     * @throws ValidationException
     */
    public function validate(Puzzle $puzzle): void
    {
        $game = $puzzle->getAttributeValue('game');
        if (! $game instanceof Game) {
            throw ValidationException::withMessages(['game' => 'A puzzle needs a game.']);
        }

        $schema = PuzzleSchemas::for($game);
        $data = [
            'content' => $puzzle->getAttributeValue('content'),
            'solution' => $puzzle->getAttributeValue('solution'),
            'difficulty' => $puzzle->getAttributeValue('difficulty'),
            'context_id' => $puzzle->getAttributeValue('context_id'),
            'tags' => $puzzle->getAttributeValue('tags'),
        ];
        $rules = [
            'difficulty' => ['nullable', 'integer', 'between:1,3'],
            'tags' => ['nullable', 'array', 'list'],
            'tags.*' => ['string', 'distinct', 'regex:/^Q[1-9][0-9]*$/'],
            'context_id' => [
                'nullable', 'integer',
                Rule::exists('entities', 'id')->whereIn('kind', array_map(fn (EntityKind $kind) => $kind->value, PuzzleSchema::CONTEXT_KINDS)),
            ],
            ...$schema->rules(),
        ];

        $validator = ValidatorFactory::make($data, $rules);
        $validator->after(function (Validator $validator) use ($schema, $data) {
            if ($validator->errors()->isEmpty()) {
                $schema->after($data['content'], $data['solution'], $validator);
            }
        });
        $validator->validate();
    }
}
