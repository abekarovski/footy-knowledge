<?php

namespace App\Catalogue\Fetch\Github;

use App\Catalogue\Identity\Resolution;

/**
 * The review.jsonl lines one fetch writes: the lines of its own source, each once (a ref, kind and reason come once),
 * counted by reason. The lines of the other sources stay as committed (merged()).
 *
 * @phpstan-import-type ReviewRow from Resolution
 */
final class ReviewList
{
    /** @var array<string, ReviewRow> */
    private array $rows = [];

    /** @var array<string, int> */
    private array $reasons = [];

    public function __construct(public readonly string $source) {}

    /**
     * @param  list<string>  $candidates
     */
    public function add(string $ref, string $kind, string $name, ?string $team, ?string $date, string $reason, array $candidates = []): void
    {
        $key = "{$ref}\0{$kind}\0{$reason}";
        if (isset($this->rows[$key])) {
            return;
        }
        $this->rows[$key] = [
            'source' => $this->source,
            'ref' => $ref,
            'kind' => $kind,
            'name' => $name,
            'team' => $team,
            'date' => $date,
            'reason' => $reason,
            'candidates' => $candidates,
        ];
        $this->reasons[$reason] = ($this->reasons[$reason] ?? 0) + 1;
    }

    /** The line of an ambiguous or unresolved name; a resolved one adds nothing. */
    public function addResolution(Resolution $resolution): void
    {
        $row = $resolution->reviewRow();
        if ($row !== null) {
            $this->add($row['ref'], $row['kind'], $row['name'], $row['team'], $row['date'], $row['reason'], $row['candidates']);
        }
    }

    public function count(): int
    {
        return count($this->rows);
    }

    /** @return array<string, int> lines per reason, by reason */
    public function reasons(): array
    {
        ksort($this->reasons);

        return $this->reasons;
    }

    /**
     * Every committed line of another source and this fetch's lines: what review.jsonl holds afterwards.
     *
     * @param  list<array<string, mixed>>  $committed  the lines of review.jsonl now
     * @return list<array<string, mixed>>
     */
    public function merged(array $committed): array
    {
        return [...array_values(array_filter($committed, fn (array $row): bool => $row['source'] !== $this->source)), ...array_values($this->rows)];
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        return array_values($this->rows);
    }
}
