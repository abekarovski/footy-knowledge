<?php

namespace App\Content\Drafting;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Drafts "What was the score of A v B?" Quickfire items for one men's World Cup from one dataset, each cross-checked
 * against a second one. A match the second dataset lacks, or scores differently, is left out and reported.
 *
 * Sources ({source} of content:draft-results):
 * - fjelstul: jfjelstul/worldcup data-csv/matches.csv, checked against martj42/international_results results.csv.
 * - worldcup: openfootball/worldcup.json <season>/worldcup.json, checked against Fjelstul matches.csv.
 * Seasons: the men's World Cup years in Datasets::MEN_WORLD_CUP_YEARS.
 */
class ResultsDrafter
{
    public const string FJELSTUL = 'fjelstul';

    public const string WORLDCUP = 'worldcup';

    public const array SOURCES = [self::FJELSTUL, self::WORLDCUP];

    public function __construct(private readonly WorldCupData $data) {}

    /** Why the source and season can't be drafted, or null when they can. */
    public static function invalid(string $source, string $season): ?string
    {
        if (! in_array($source, self::SOURCES, true)) {
            return "Unknown source \"{$source}\". Supported: ".implode(', ', self::SOURCES);
        }
        if (! ctype_digit($season) || ! in_array((int) $season, Datasets::MEN_WORLD_CUP_YEARS, true)) {
            return "Unsupported season \"{$season}\" for {$source}. Supported: ".implode(', ', Datasets::MEN_WORLD_CUP_YEARS);
        }

        return null;
    }

    public function draft(string $source, string $season): DraftBatch
    {
        if (($problem = self::invalid($source, $season)) !== null) {
            throw new InvalidArgumentException($problem);
        }
        $year = (int) $season;

        if ($source === self::FJELSTUL) {
            $matches = array_map(WorldCupData::fjelstulMatch(...), $this->data->fjelstulMatchRows($year));
            $checks = $this->data->martj42MatchesByKey();
            $primary = ['url' => Datasets::permalink(Datasets::FJELSTUL, Datasets::FJELSTUL_MATCHES), 'name' => 'Fjelstul matches.csv', 'note' => Datasets::FJELSTUL_ATTRIBUTION];
            $check = ['url' => Datasets::permalink(Datasets::MARTJ42, Datasets::MARTJ42_RESULTS), 'name' => 'martj42 results.csv', 'note' => null];
        } else {
            $path = WorldCupData::openfootballPath($year);
            $matches = $this->data->openfootballMatches($year);
            $checks = $this->data->fjelstulMatchesByKey($year);
            $primary = ['url' => Datasets::permalink(Datasets::OPENFOOTBALL_WORLDCUP, $path), 'name' => "openfootball {$path}", 'note' => null];
            $check = ['url' => Datasets::permalink(Datasets::FJELSTUL, Datasets::FJELSTUL_MATCHES), 'name' => 'Fjelstul matches.csv', 'note' => Datasets::FJELSTUL_ATTRIBUTION];
        }

        $items = [];
        $disagreements = [];
        foreach ($matches as $match) {
            $other = $checks[$match->key()] ?? null;
            if ($other === null) {
                $disagreements[] = "{$match->title()} ({$match->date}): no match on that date in {$check['name']}";

                continue;
            }
            if ($match->scoreOf($other) !== $match->score()) {
                $disagreements[] = "{$match->title()} ({$match->date}): {$match->score()} in {$primary['name']}, {$check['name']} has {$match->scoreOf($other)}";

                continue;
            }
            $items[] = $this->item($year, $match, $other, $primary, $check);
        }

        return new DraftBatch($items, $disagreements);
    }

    /**
     * @param  array{url: string, name: string, note: string|null}  $primary
     * @param  array{url: string, name: string, note: string|null}  $check
     * @return array<string, mixed>
     */
    private function item(int $year, MatchResult $match, MatchResult $other, array $primary, array $check): array
    {
        $note = fn (array $dataset, MatchResult $m) => implode('. ', array_filter(["{$m->date} {$m->title()} {$m->score()}", $dataset['note']]));

        return [
            'key' => Str::slug("world-cup-{$year}-{$match->team1}-{$match->team2}-{$match->date}"),
            'question' => "What was the score of {$match->title()} at the {$year} FIFA World Cup ({$match->stage}, {$match->date})"
                .($match->extraTime ? ', after extra time?' : '?'),
            'options' => $this->options($match->score1, $match->score2),
            'answer' => $match->score(),
            'facts_as_of' => null,
            'sources' => [
                ['url' => $primary['url'], 'note' => $note($primary, $match)],
                ['url' => $check['url'], 'note' => $note($check, $other)],
            ],
        ];
    }

    /**
     * The score and three near scores, sorted.
     *
     * @return list<string>
     */
    private function options(int $a, int $b): array
    {
        $candidates = [[$a, $b], [$b, $a], [$a + 1, $b], [$a, $b + 1], [$a + 1, $b + 1], [$a - 1, $b], [$a, $b - 1], [$a + 2, $b]];
        $options = [];
        foreach ($candidates as [$x, $y]) {
            if ($x >= 0 && $y >= 0) {
                $options["{$x}-{$y}"] = true;
            }
            if (count($options) === 4) {
                break;
            }
        }
        $options = array_keys($options);
        sort($options);

        return $options;
    }
}
