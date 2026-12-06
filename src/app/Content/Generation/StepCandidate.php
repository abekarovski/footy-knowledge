<?php

namespace App\Content\Generation;

/** A possible Step by Step answer with every clue its builder can make. */
final readonly class StepCandidate
{
    /**
     * @param  string  $kind  player, club, nation, stadium or competition
     * @param  int|null  $sitelinks  the answer's sitelink count (a nation: its men's national team's)
     * @param  list<string>  $aliases  stored alias texts
     * @param  string|null  $nation  a person's nation QID, else null
     * @param  list<string>  $tags  extra tags of the answer (a nation: its men's national team), QIDs
     * @param  list<Clue>  $clues
     * @param  int|null  $rating  the count the difficulty is read from; null means $sitelinks
     */
    public function __construct(
        public string $kind,
        public string $qid,
        public string $name,
        public ?int $sitelinks,
        public array $aliases,
        public ?string $nation,
        public array $tags,
        public array $clues,
        public ?int $rating = null,
    ) {}
}
