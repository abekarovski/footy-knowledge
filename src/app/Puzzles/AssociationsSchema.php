<?php

namespace App\Puzzles;

use App\Enums\PuzzleEntityRole;
use Illuminate\Validation\Validator;

/**
 * content {"columns": [{"key", "clues": [4 strings]}] x 4}, solution {"columns": [{"key", "answer": answer,
 * "extra_aliases"}] x 4, "final": {"text", "accept", "keyword_groups"}}. Keys are A, B, C, D in that order in
 * both. Keyword strings are stored as given: keys like " cl " rely on their spaces as word boundaries.
 */
class AssociationsSchema extends PuzzleSchema
{
    public const array KEYS = ['A', 'B', 'C', 'D'];

    public const int CLUES = 4;

    public function rules(): array
    {
        return [
            'content' => ['required', 'array:columns'],
            'content.columns' => ['required', 'array', 'list', 'size:'.count(self::KEYS)],
            'content.columns.*' => ['required', 'array:key,clues'],
            'content.columns.*.key' => ['required', 'string'],
            ...$this->strings('content.columns.*.clues', self::CLUES),
            'solution' => ['required', 'array:columns,final'],
            'solution.columns' => ['required', 'array', 'list', 'size:'.count(self::KEYS)],
            'solution.columns.*' => ['required', 'array:key,answer,extra_aliases'],
            'solution.columns.*.key' => ['required', 'string'],
            ...$this->answer('solution.columns.*.answer'),
            'solution.columns.*.extra_aliases' => ['present', 'array', 'list'],
            'solution.columns.*.extra_aliases.*' => ['required', 'string'],
            'solution.final' => ['required', 'array:text,accept,keyword_groups'],
            'solution.final.text' => ['required', 'string', 'max:255'],
            'solution.final.accept' => ['present', 'array', 'list'],
            'solution.final.accept.*' => ['required', 'string'],
            'solution.final.keyword_groups' => ['present', 'array', 'list'],
            'solution.final.keyword_groups.*' => ['required', 'array', 'list', 'min:1'],
            'solution.final.keyword_groups.*.*' => ['required', 'string'],
        ];
    }

    public function after(array $content, array $solution, Validator $validator): void
    {
        foreach (['content' => $content['columns'], 'solution' => $solution['columns']] as $part => $columns) {
            $keys = array_column($columns, 'key');
            if ($keys !== self::KEYS) {
                $validator->errors()->add("$part.columns", 'Column keys must be A, B, C, D in that order, got '.implode(', ', $keys).'.');
            }
        }
    }

    public function entityLinks(array $solution): array
    {
        $links = [];
        foreach ($solution['columns'] ?? [] as $column) {
            array_push($links, ...$this->link($column['answer'] ?? null, PuzzleEntityRole::Answer));
        }

        return $links;
    }
}
