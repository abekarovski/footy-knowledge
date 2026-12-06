<?php

namespace App\Content\Generation;

/** One clue a builder can make for a Step by Step answer. The assembler picks and orders them. */
final readonly class Clue
{
    /**
     * @param  string  $type  the kind of information the clue gives (a puzzle holds at most content.step_by_step.max_per_type of one)
     * @param  int  $rank  the place of that row in the ladder, 1 hardest
     * @param  int  $sitelinks  the sitelink count of the entity the clue names, 0 when it names none or it is unknown
     * @param  list<array{url: string, note: string}>  $sources
     * @param  list<string>  $tags  QIDs
     * @param  string  $fact  the catalogue fact the clue states, e.g. "club:Q9617"; no puzzle states one fact twice
     */
    public function __construct(
        public string $type,
        public int $rank,
        public string $text,
        public int $sitelinks,
        public array $sources,
        public array $tags,
        public string $fact = '',
    ) {}
}
