<?php

namespace App\Content\Generation;

/**
 * One link a generated Connections puzzle can ask for: a left and a right answer, and what keeps it apart from other
 * pairs. Two pairs clash, and so never share a puzzle, when their $uses overlap or when one's $avoids meets the
 * other's $uses.
 */
final readonly class Pair
{
    /**
     * @param  string  $key  "<left QID>|<right QID or right text>": the pair's identity, whatever its texts
     * @param  array{text: string, entity_id: int|null}  $left
     * @param  array{text: string, entity_id: int|null}  $right
     * @param  list<string>  $uses  "e:<QID>" per linked entity, "l:<norm of the left text>", "r:<norm of the right text>"
     * @param  list<string>  $avoids  "e:<QID>" of entities that must not appear next to this pair
     * @param  int  $score  the lowest sitelink count of the pair's linked entities, a right-side nation left out
     */
    public function __construct(
        public string $key,
        public array $left,
        public array $right,
        public array $uses,
        public array $avoids,
        public int $score,
    ) {}
}
