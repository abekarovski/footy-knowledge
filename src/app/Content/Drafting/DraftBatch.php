<?php

namespace App\Content\Drafting;

/** One drafting run: the items for the draft file, the disagreements left out of it, and what was skipped. */
final readonly class DraftBatch
{
    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $disagreements
     * @param  list<string>  $skipped
     */
    public function __construct(
        public array $items,
        public array $disagreements = [],
        public array $skipped = [],
    ) {}
}
