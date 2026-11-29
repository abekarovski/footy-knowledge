<?php

namespace App\Content\Drafting;

use App\Content\Wikidata\WikidataClient;
use Illuminate\Support\Str;

/**
 * Drafts "Who won the <edition>?" Quickfire items from Wikidata, cross-checked against the datasets: the winner
 * against Fjelstul tournaments.csv, the final against Fjelstul matches.csv and martj42 results.csv. An edition where
 * any of them disagrees is left out of the draft and reported.
 */
class WinnersDrafter
{
    /**
     * Competitions with a dataset to cross-check against: QID => the Fjelstul tournament name.
     *
     * @var array<string, string>
     */
    public const array COMPETITIONS = [
        'Q19317' => WorldCupData::FJELSTUL_TOURNAMENT,
    ];

    /** sports season of league or competition (P3450). */
    public const string EDITION_OF = 'P3450';

    public const string WINNER = 'P1346';

    public const string POINT_IN_TIME = 'P585';

    public const string START_TIME = 'P580';

    public function __construct(
        private readonly WikidataClient $wikidata,
        private readonly WorldCupData $data,
    ) {}

    public static function query(string $competition): string
    {
        return 'SELECT ?edition WHERE { ?edition wdt:'.self::EDITION_OF." wd:{$competition} . }";
    }

    public function draft(string $competition): DraftBatch
    {
        $editions = $this->wikidata->entities(WikidataItems::qids($this->wikidata->sparql(self::query($competition)), 'edition'));

        $candidates = [];
        $skipped = [];
        $disagreements = [];
        foreach ($editions as $qid => $edition) {
            $label = WikidataItems::label($edition) ?? $qid;
            $winners = WikidataItems::best($edition, self::WINNER);
            if ($winners === []) {
                $skipped[] = "{$label} ({$qid}): no winner on Wikidata";

                continue;
            }
            if (count($winners) > 1) {
                $disagreements[] = "{$label} ({$qid}): Wikidata has ".count($winners).' winner statements';

                continue;
            }
            $year = $this->year($edition);
            if ($year === null) {
                $disagreements[] = "{$label} ({$qid}): no year (P585 or P580) on Wikidata";

                continue;
            }
            $candidates[] = ['qid' => $qid, 'label' => $label, 'year' => $year, 'revision' => WikidataItems::revision($edition), 'winner' => (string) WikidataItems::item($winners[0])];
        }
        usort($candidates, fn (array $a, array $b) => [$a['year'], $a['qid']] <=> [$b['year'], $b['qid']]);

        $teams = $this->wikidata->entities(array_values(array_unique(array_column($candidates, 'winner'))));
        $tournaments = $this->data->fjelstulTournaments();
        $martj42 = $this->data->martj42MatchesByKey();
        $finals = $this->finals(array_keys($tournaments));

        $agreed = [];
        foreach ($candidates as $edition) {
            $problem = $this->check($edition, $teams, $tournaments, $finals, $martj42);
            if ($problem !== null) {
                $disagreements[] = "{$edition['label']} ({$edition['qid']}): {$problem}";

                continue;
            }
            $agreed[] = $edition;
        }

        $items = array_map(fn (array $edition) => $this->item($edition, $tournaments, $finals, $martj42), $agreed);

        return new DraftBatch($items, $disagreements, $skipped);
    }

    /** @param  array<string, mixed>  $edition */
    private function year(array $edition): ?int
    {
        foreach ([self::POINT_IN_TIME, self::START_TIME] as $property) {
            foreach (WikidataItems::best($edition, $property) as $statement) {
                $time = WikidataItems::time($statement);
                if ($time !== null && $time['precision'] >= 9) {
                    return (int) mb_substr($time['date'], 0, 4);
                }
            }
        }

        return null;
    }

    /**
     * The Fjelstul final of each year that had one (the last one by date, should a final have been replayed).
     *
     * @param  list<int>  $years
     * @return array<int, array<string, string>>
     */
    private function finals(array $years): array
    {
        $finals = [];
        foreach ($years as $year) {
            foreach ($this->data->fjelstulMatchRows($year) as $row) {
                if ($row['stage_name'] === 'final') {
                    $finals[$year] = $row;
                }
            }
        }

        return $finals;
    }

    /**
     * Whether the tournament was decided by a final: only then do check() and item() cross-check and cite one.
     *
     * @param  array<string, string>  $tournament
     */
    private function hasFinal(array $tournament): bool
    {
        return $tournament['final'] === '1';
    }

    /**
     * Why the datasets disagree with Wikidata on this edition, or null when they agree.
     *
     * @param  array{qid: string, label: string, year: int, revision: int, winner: string}  $edition
     * @param  array<string, array<string, mixed>>  $teams
     * @param  array<int, array<string, string>>  $tournaments
     * @param  array<int, array<string, string>>  $finals
     * @param  array<string, MatchResult>  $martj42
     */
    private function check(array $edition, array $teams, array $tournaments, array $finals, array $martj42): ?string
    {
        $year = $edition['year'];
        $tournament = $tournaments[$year] ?? null;
        if ($tournament === null) {
            return "no {$year} row in Fjelstul tournaments.csv";
        }
        $teamLabel = isset($teams[$edition['winner']]) ? WikidataItems::label($teams[$edition['winner']]) : null;
        if ($teamLabel === null) {
            return "winner {$edition['winner']} has no English label on Wikidata";
        }
        $wikidataWinner = TeamNames::fromWikidataLabel($teamLabel);
        if (! TeamNames::same($wikidataWinner, $tournament['winner'])) {
            return "Wikidata winner {$wikidataWinner}, Fjelstul tournaments.csv winner {$tournament['winner']}";
        }
        if (! $this->hasFinal($tournament)) {
            return null;
        }

        $row = $finals[$year] ?? null;
        if ($row === null) {
            return "no final in Fjelstul matches.csv for {$year}";
        }
        $final = WorldCupData::fjelstulMatch($row);
        // The result columns, not the score: a final can be decided on penalties.
        $finalWinner = $row['home_team_win'] === '1' ? $final->team1 : ($row['away_team_win'] === '1' ? $final->team2 : null);
        if ($finalWinner === null || ! TeamNames::same($finalWinner, $tournament['winner'])) {
            return 'Fjelstul matches.csv final winner '.($finalWinner ?? 'none').", tournaments.csv winner {$tournament['winner']}";
        }
        $other = $martj42[$final->key()] ?? null;
        if ($other === null) {
            return "final {$final->title()} ({$final->date}) not in martj42 results.csv";
        }
        if ($final->scoreOf($other) !== $final->score()) {
            return "final {$final->title()} {$final->score()} in Fjelstul matches.csv, martj42 results.csv has {$final->scoreOf($other)}";
        }

        return null;
    }

    /**
     * @param  array{qid: string, label: string, year: int, revision: int, winner: string}  $edition
     * @param  array<int, array<string, string>>  $tournaments
     * @param  array<int, array<string, string>>  $finals
     * @param  array<string, MatchResult>  $martj42
     * @return array<string, mixed>
     */
    private function item(array $edition, array $tournaments, array $finals, array $martj42): array
    {
        $year = $edition['year'];
        $answer = $tournaments[$year]['winner'];
        $sources = [
            [
                'url' => WikidataItems::revisionUrl($edition['qid'], $edition['revision']),
                'note' => "Wikidata {$edition['qid']}, revision {$edition['revision']}: winner (".self::WINNER.')',
            ],
            [
                'url' => Datasets::permalink(Datasets::FJELSTUL, Datasets::FJELSTUL_TOURNAMENTS),
                'note' => "{$tournaments[$year]['tournament_id']} winner. ".Datasets::FJELSTUL_ATTRIBUTION,
            ],
        ];
        if ($this->hasFinal($tournaments[$year])) {
            $final = WorldCupData::fjelstulMatch($finals[$year]);
            $sources[] = [
                'url' => Datasets::permalink(Datasets::FJELSTUL, Datasets::FJELSTUL_MATCHES),
                'note' => "{$finals[$year]['match_id']} final {$final->title()} {$final->score()}. ".Datasets::FJELSTUL_ATTRIBUTION,
            ];
            $sources[] = [
                'url' => Datasets::permalink(Datasets::MARTJ42, Datasets::MARTJ42_RESULTS),
                'note' => "Final {$final->date} {$martj42[$final->key()]->title()}",
            ];
        }

        return [
            'key' => Str::slug("{$edition['label']} winner"),
            'question' => "Who won the {$edition['label']}?",
            'options' => $this->options($year, $answer, $tournaments, $finals),
            'answer' => $answer,
            'facts_as_of' => null,
            'sources' => $sources,
        ];
    }

    /**
     * The answer and three other finalists, nearest years first (this year's runner-up first), sorted by name.
     *
     * @param  array<int, array<string, string>>  $tournaments
     * @param  array<int, array<string, string>>  $finals
     * @return list<string>
     */
    private function options(int $year, string $answer, array $tournaments, array $finals): array
    {
        $pool = [];
        foreach ($tournaments as $y => $row) {
            $names = [$row['winner']];
            if (isset($finals[$y])) {
                $final = WorldCupData::fjelstulMatch($finals[$y]);
                $names = [$final->team1 === $row['winner'] ? $final->team2 : $final->team1, $row['winner']];
            }
            foreach ($names as $i => $name) {
                $pool[] = ['distance' => abs($y - $year), 'order' => $i, 'name' => $name];
            }
        }
        usort($pool, fn (array $a, array $b) => [$a['distance'], $a['order'], $a['name']] <=> [$b['distance'], $b['order'], $b['name']]);

        $options = [TeamNames::key($answer) => $answer];
        foreach ($pool as $candidate) {
            $options[TeamNames::key($candidate['name'])] ??= $candidate['name'];
            if (count($options) === 4) {
                break;
            }
        }
        $options = array_values($options);
        sort($options);

        return $options;
    }
}
