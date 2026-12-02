<?php

namespace App\Catalogue;

use App\Catalogue\Fetch\Competitions;
use App\Enums\CompetitionType;

/**
 * What CatalogueSync needs to know about the match files before it can write a match, collected in one pass over
 * them without holding a match: which years each file has its matches and goals in (as the byte offsets of the
 * lines, read again by rows()), the league tables' input, the first openfootball line of each team in each edition,
 * the finals and the World Cup 2022 count. The matches are then reconciled and written one year at a time, because a
 * match is only ever paired with another of its own date.
 *
 * The snapshot must be valid: build() trusts every key, ref and date.
 */
final class FactIndex
{
    private const array SOURCES = ['openfootball', 'martj42'];

    /** @var array<string, array<int, list<int>>> file => year => byte offsets of its lines */
    private array $offsets = [];

    /** @var array<int, list<array<string, mixed>>> year => the martj42 shootouts of the matches of that year */
    private array $shootouts = [];

    /** @var array<string, array{ref: string, retrieved: string, rows: list<array{home_name: string, away_name: string, score: mixed}>}> "competition QID|season" => the openfootball league matches, with the first one's file and retrieval date */
    private array $leagues = [];

    /** @var array<string, array<string, array{string, string}>> "competition QID|season" => team => ref and retrieved of its first openfootball match */
    private array $teams = [];

    /** @var array<string, list<array<string, mixed>>> "competition QID|season" => the openfootball matches of round "Final" outside leagues */
    private array $finals = [];

    private int $worldCup2022 = 0;

    private function __construct(private readonly string $dir) {}

    public static function build(CatalogueSnapshot $snapshot): self
    {
        $index = new self($snapshot->path());

        /** @var array<string, array<string, int>> $yearOf source => match ref => year */
        $yearOf = ['openfootball' => [], 'martj42' => []];
        foreach (self::SOURCES as $source) {
            if (! $snapshot->has("$source/matches")) {
                continue;
            }
            foreach (JsonLines::scan($index->path("$source/matches")) as $offset => $match) {
                $year = (int) mb_substr((string) $match['date'], 0, 4);
                $index->offsets["$source/matches"][$year][] = $offset;
                $yearOf[$source][(string) $match['ref']] = $year;
                if ($source === 'openfootball') {
                    $index->addOpenfootball($match);
                }
            }
        }

        foreach (self::SOURCES as $source) {
            if (! $snapshot->has("$source/goals")) {
                continue;
            }
            foreach (JsonLines::scan($index->path("$source/goals")) as $offset => $goal) {
                $year = $yearOf[$source][(string) $goal['match']] ?? null;
                if ($year !== null) {
                    $index->offsets["$source/goals"][$year][] = $offset;
                }
            }
        }

        if ($snapshot->has('martj42/shootouts')) {
            foreach (JsonLines::read($index->path('martj42/shootouts')) as $shootout) {
                $year = $yearOf['martj42'][(string) $shootout['match']] ?? null;
                if ($year !== null) {
                    $index->shootouts[$year][] = $shootout;
                }
            }
        }

        return $index;
    }

    /**
     * Every year that has a match in either file, ascending.
     *
     * @return list<int>
     */
    public function years(): array
    {
        $years = array_keys(($this->offsets['openfootball/matches'] ?? []) + ($this->offsets['martj42/matches'] ?? []));
        sort($years);

        return $years;
    }

    /**
     * The lines of a match or goals file ('openfootball/matches', 'martj42/goals', ...) that belong to one year; none
     * for a file the snapshot does not have.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(string $file, int $year): array
    {
        if (! isset($this->offsets[$file][$year])) {
            return [];
        }

        return iterator_to_array(JsonLines::at($this->path($file), $this->offsets[$file][$year]), false);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function shootouts(int $year): array
    {
        return $this->shootouts[$year] ?? [];
    }

    /**
     * @return array<string, array{ref: string, retrieved: string, rows: list<array{home_name: string, away_name: string, score: mixed}>}>
     */
    public function leagues(): array
    {
        return $this->leagues;
    }

    /**
     * @return array<string, array<string, array{string, string}>>
     */
    public function teams(): array
    {
        return $this->teams;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function finals(): array
    {
        return $this->finals;
    }

    /** The openfootball matches of the 2022 World Cup. */
    public function worldCup2022(): int
    {
        return $this->worldCup2022;
    }

    private function path(string $file): string
    {
        return "$this->dir/$file.jsonl";
    }

    /**
     * @param  array<string, mixed>  $match
     */
    private function addOpenfootball(array $match): void
    {
        $key = Competitions::qidOf($match['competition']).'|'.$match['season'];
        foreach ([$match['home'], $match['away']] as $team) {
            $this->teams[$key][$team] ??= [$match['ref'], $match['retrieved']];
        }
        if ($match['competition'] === 'world_cup' && $match['season'] === '2022') {
            $this->worldCup2022++;
        }

        if (Competitions::ALL[$match['competition']]['type'] === CompetitionType::League) {
            $this->leagues[$key] ??= ['ref' => explode('#', (string) $match['ref'])[0], 'retrieved' => (string) $match['retrieved'], 'rows' => []];
            $this->leagues[$key]['rows'][] = ['home_name' => $match['home'], 'away_name' => $match['away'], 'score' => $match['score']];
        } elseif ($match['round'] === 'Final') {
            $this->finals[$key][] = $match;
        }
    }
}
