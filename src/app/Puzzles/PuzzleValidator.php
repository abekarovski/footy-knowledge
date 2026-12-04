<?php

namespace App\Puzzles;

use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleCategory;
use App\Models\Puzzle;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validates a puzzle on every save: its difficulty (1 to PuzzleSchema::maxDifficulty() of its game), its tags (a list
 * of distinct Wikidata QIDs), its context against PuzzleSchema::CONTEXT_KINDS and its category (Connections only).
 * Content and solution are checked against the game's schema when the puzzle is new or one of them (or the game)
 * changed, so a stored puzzle of an earlier shape (a Connections puzzle of ten pairs) can still be retired.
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
        $edited = ! $puzzle->exists || $puzzle->isDirty('game')
            || ! Puzzle::sameJson($puzzle->getOriginal('content'), $puzzle->getAttributeValue('content'))
            || ! Puzzle::sameJson($puzzle->getOriginal('solution'), $puzzle->getAttributeValue('solution'));
        $data = [
            'content' => $puzzle->getAttributeValue('content'),
            'solution' => $puzzle->getAttributeValue('solution'),
            'difficulty' => $puzzle->getAttributeValue('difficulty'),
            'context_id' => $puzzle->getAttributeValue('context_id'),
            'category' => $puzzle->category?->value,
            'tags' => $puzzle->getAttributeValue('tags'),
        ];
        $rules = [
            'difficulty' => ['nullable', 'integer', 'between:1,'.$schema->maxDifficulty()],
            'tags' => ['nullable', 'array', 'list'],
            'tags.*' => ['string', 'distinct', 'regex:/^Q[1-9][0-9]*$/'],
            'context_id' => [
                'nullable', 'integer',
                Rule::exists('entities', 'id')->whereIn('kind', array_map(fn (EntityKind $kind) => $kind->value, PuzzleSchema::CONTEXT_KINDS)),
            ],
            'category' => $game === Game::Connections ? ['nullable', Rule::enum(PuzzleCategory::class)] : ['prohibited'],
            ...($edited ? $schema->rules() : []),
        ];

        $validator = ValidatorFactory::make($data, $rules);
        $validator->after(function (Validator $validator) use ($schema, $data, $edited) {
            if ($edited && $validator->errors()->isEmpty()) {
                $schema->after($data['content'], $data['solution'], $validator);
            }
        });
        $validator->validate();
    }
}
