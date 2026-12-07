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
     * @param  list<string>  $keys  what the clue names: "edition:<edition QID>" for every edition, "entity:<QID>" for every
     *                              club, nation (a national team by its nation's QID), person and stadium, "place" for a
     *                              location clue; a clue about an unnamed entity carries no "entity:" key. No puzzle holds
     *                              one key twice
     * @param  array<string, int|string>|null  $match  the predicate FirstClueCounter counts, ['rule' => <rule>, ...params]
     *                                                 (QIDs and scalars only); null: never a first clue
     */
    public function __construct(
        public string $type,
        public int $rank,
        public string $text,
        public int $sitelinks,
        public array $sources,
        public array $tags,
        public string $fact = '',
        public array $keys = [],
        public ?array $match = null,
    ) {}
}
