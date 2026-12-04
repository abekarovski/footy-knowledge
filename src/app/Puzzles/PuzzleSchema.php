<?php

namespace App\Puzzles;

use App\Enums\EntityKind;
use App\Enums\PuzzleEntityRole;
use Illuminate\Validation\Validator;

/**
 * Shape of one game's puzzle content and solution. Rules address the data as content.* and solution.*; an
 * answer is {"text": string, "entity_id": int|null}, and every entity_id must exist.
 */
abstract class PuzzleSchema
{
    /**
     * The kinds of entity a puzzle's context (puzzles.context_id) can be: what the puzzle is about.
     *
     * @var list<EntityKind>
     */
    public const array CONTEXT_KINDS = [EntityKind::Competition, EntityKind::Edition, EntityKind::Club, EntityKind::NationalTeam];

    /**
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * Checks the rules can't express. Runs only when the rules passed, so the shape is known to be right.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     */
    public function after(array $content, array $solution, Validator $validator): void {}

    /**
     * The entities the solution uses, with their role. puzzle_entities is rebuilt from this, the context (links()) and
     * the puzzle's tags (Puzzle::syncEntities()).
     *
     * @param  array<string, mixed>  $solution
     * @return list<array{int, PuzzleEntityRole}>
     */
    public function entityLinks(array $solution): array
    {
        return [];
    }

    /**
     * Every link of a puzzle's solution and context: entityLinks() of the solution, plus the context with role context.
     * puzzle_entities is rebuilt from this and the tags; the same entity may be the context and have another role.
     *
     * @param  array<string, mixed>  $solution
     * @return list<array{int, PuzzleEntityRole}>
     */
    final public function links(array $solution, ?int $contextId): array
    {
        $links = $this->entityLinks($solution);
        if ($contextId !== null) {
            $links[] = [$contextId, PuzzleEntityRole::Context];
        }

        return $links;
    }

    /**
     * Rules for an answer object at $path.
     *
     * @return array<string, mixed>
     */
    protected function answer(string $path): array
    {
        return [
            $path => ['required', 'array:text,entity_id'],
            "$path.text" => ['required', 'string', 'max:150'],
            "$path.entity_id" => ['present', 'nullable', 'integer', 'exists:entities,id'],
        ];
    }

    /**
     * Rules for a list of exactly $size non-empty strings at $path.
     *
     * @return array<string, mixed>
     */
    protected function strings(string $path, int $size): array
    {
        return [
            $path => ['required', 'array', 'list', "size:$size"],
            "$path.*" => ['required', 'string'],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $answer
     * @return list<array{int, PuzzleEntityRole}>
     */
    protected function link(?array $answer, PuzzleEntityRole $role): array
    {
        $id = $answer['entity_id'] ?? null;

        return is_int($id) ? [[$id, $role]] : [];
    }
}
