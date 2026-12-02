<?php

namespace App\Catalogue\Identity;

/**
 * The outcome of resolving one name: resolved to one QID, ambiguous (several QIDs matched at one tier) or
 * unresolved. `tier` is 0 for an override, 1 to 3 for the name tiers, null when unresolved.
 *
 * @phpstan-type ReviewRow array{source: string, ref: string, kind: string, name: string, team: ?string, date: ?string, reason: string, candidates: list<string>}
 */
final readonly class Resolution
{
    public const string RESOLVED = 'resolved';

    public const string AMBIGUOUS = 'ambiguous';

    public const string UNRESOLVED = 'unresolved';

    /**
     * @param  'person'|'club'|'national_team'  $kind
     * @param  list<string>  $candidates  the QIDs that matched, by QID number; empty unless ambiguous
     */
    public function __construct(
        public string $status,
        public string $kind,
        public string $source,
        public string $ref,
        public string $name,
        public ?string $team,
        public ?string $date,
        public ?string $qid = null,
        public ?int $tier = null,
        public array $candidates = [],
    ) {}

    public function isResolved(): bool
    {
        return $this->status === self::RESOLVED;
    }

    /**
     * The `review.jsonl` row of an ambiguous or unresolved name (keys in the file's order); null when resolved.
     *
     * @return ReviewRow|null
     */
    public function reviewRow(): ?array
    {
        if ($this->isResolved()) {
            return null;
        }

        return [
            'source' => $this->source,
            'ref' => $this->ref,
            'kind' => $this->kind,
            'name' => $this->name,
            'team' => $this->team,
            'date' => $this->date,
            'reason' => $this->status,
            'candidates' => $this->candidates,
        ];
    }
}
