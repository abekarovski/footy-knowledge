<?php

namespace App\Content\Generation;

/** One clue a builder can make for a Step by Step answer. The assembler picks and orders them. */
final readonly class Clue
{
    /**
     * @param  string  $type  the ladder row the clue comes from
     * @param  int  $rank  the place of that row in the ladder, 1 hardest
     * @param  int  $sitelinks  the sitelink count of the entity the clue names, 0 when it names none or it is unknown
     * @param  list<array{url: string, note: string}>  $sources
     * @param  list<string>  $tags  QIDs
     */
    public function __construct(
        public string $type,
        public int $rank,
        public string $text,
        public int $sitelinks,
        public array $sources,
        public array $tags,
    ) {}
}
