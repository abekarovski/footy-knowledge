<?php

namespace App\Puzzles;

use App\Enums\PuzzleEntityRole;
use App\Support\TextNormalizer;
use Illuminate\Validation\Validator;

/**
 * content {"title"}, solution {"pairs": [{"left": answer, "right": answer}] x 10}. The right column is shown
 * shuffled and links are checked by index, so two right texts that normalise the same would make a
 * correct-looking link wrong: they must differ after norm().
 */
class ConnectionsSchema extends PuzzleSchema
{
    public const int PAIRS = 10;

    public function rules(): array
    {
        return [
            'content' => ['required', 'array:title'],
            'content.title' => ['required', 'string', 'max:150'],
            'solution' => ['required', 'array:pairs'],
            'solution.pairs' => ['required', 'array', 'list', 'size:'.self::PAIRS],
            'solution.pairs.*' => ['required', 'array:left,right'],
            ...$this->answer('solution.pairs.*.left'),
            ...$this->answer('solution.pairs.*.right'),
        ];
    }

    public function after(array $content, array $solution, Validator $validator): void
    {
        $seen = [];
        foreach ($solution['pairs'] as $i => $pair) {
            $norm = TextNormalizer::norm($pair['right']['text']);
            if (isset($seen[$norm])) {
                $validator->errors()->add("solution.pairs.$i.right.text", "Right text \"{$pair['right']['text']}\" is the same as pair {$seen[$norm]} after normalising.");
            }
            $seen[$norm] ??= $i;
        }
    }

    public function entityLinks(array $solution): array
    {
        $links = [];
        foreach ($solution['pairs'] ?? [] as $pair) {
            array_push($links, ...$this->link($pair['left'] ?? null, PuzzleEntityRole::Left), ...$this->link($pair['right'] ?? null, PuzzleEntityRole::Right));
        }

        return $links;
    }
}
