<?php

namespace App\Content\Generation\Associations;

use App\Enums\EntityKind;
use App\Enums\Position;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Closure;
use RuntimeException;

/**
 * The generated Associations puzzles of database/content/associations-generated.json: four answers that share one link,
 * the link being the final. A link kind (the key prefix) has anchors (a club, a nation, a squad, a year); each anchor
 * gives up to `per_anchor` puzzles with disjoint answers, each kind up to `caps` puzzles, the best known anchors and
 * answers first (a squad that won its edition before any other squad). A puzzle of the previous file stays, under the
 * same key, as long as its anchor and four answers still satisfy the link and still carry a column; its texts are
 * built again. Every item has a clue A1 of its own that no hand-written puzzle starts with.
 *
 * The items depend only on the facts, the previous items and the used clues: running generate() on its own result
 * returns it unchanged.
 *
 * @phpstan-import-type Cite from ClueBuilder
 * @phpstan-import-type Column from ClueBuilder
 * @phpstan-import-type FinalAnswer from FinalBuilder
 * @phpstan-import-type SquadFact from CatalogueFacts
 * @phpstan-import-type HonourFact from CatalogueFacts
 *
 * @phpstan-type Anchor array{id: string, key: string, order: list<int|string>, answers: list<int>, links: list<int>, excluded: array<string, true>, cites: Closure(int): list<Cite>, final: Closure(): FinalAnswer}
 * @phpstan-type Ending array{final: FinalAnswer, words: array<string, true>}
 * @phpstan-type Selected array{anchor: Anchor, columns: list<Column>}
 * @phpstan-type Item array<string, mixed>
 */
final class AssociationsGenerator
{
    /** The link kinds, in the order they are filled; each is a key prefix. */
    public const array KINDS = [
        'club', 'nation-players', 'nation-clubs', 'nation-stadiums', 'winners', 'squad', 'born', 'two-clubs', 'founded', 'shirt',
    ];

    private const int ANSWERS = 4;

    /** The length of puzzles.label and of a pack key. */
    private const int KEY_MAX = 150;

    /** The length of a final's text in the pack. */
    private const int FINAL_MAX = 255;

    /** A run settles at once or after one more pass; more means the selection does not converge. */
    private const int PASSES = 10;

    private CatalogueFacts $facts;

    private ClueBuilder $clues;

    /** @var array<string, array<string, Column|null>> anchor id => answer => its column */
    private array $columns = [];

    /** @var array<string, Ending|null> anchor id => its final, built for the anchors a puzzle is tried on only */
    private array $endings = [];

    /** @var array<string, string> clue => its norm() */
    private array $norms = [];

    /** @var array<string, array<string, array<int, true>>> 'team' or 'nation' => words of a name => the entities named so */
    private array $nameParts = [];

    /** @var array<int, bool> club or nation => keyable() */
    private array $keyable = [];

    /**
     * @param  array{int, int}  $bands  Popularity::difficulty()
     * @param  array<string, int>  $caps  puzzles per kind
     * @param  array<string, int>  $perAnchor  puzzles per anchor of a kind
     */
    public function __construct(
        private readonly AnswerMatcher $matcher,
        private readonly array $bands,
        private readonly array $caps,
        private readonly array $perAnchor,
    ) {}

    /**
     * @param  array<mixed>  $previous  the items of the current file
     * @param  list<string>  $usedA1  norm() of the clue A1 of every hand-written puzzle
     * @return list<Item> sorted by key
     */
    public function generate(CatalogueFacts $facts, array $previous, array $usedA1): array
    {
        $this->facts = $facts;
        $this->clues = new ClueBuilder($facts, $this->matcher);
        $this->columns = [];
        $this->endings = [];
        $this->norms = [];
        $this->nameParts = [];
        $this->keyable = [];

        $anchors = [];
        foreach (self::KINDS as $kind) {
            $anchors[$kind] = $this->anchors($kind);
            usort($anchors[$kind], fn (array $a, array $b) => $a['order'] <=> $b['order']);
        }
        $used = array_fill_keys($usedA1, true);

        // What one pass keeps, drops or adds can free or take a clue A1: pass again until nothing changes.
        $items = $this->pass($anchors, $previous, $used);
        for ($pass = 1; $pass < self::PASSES; $pass++) {
            $next = $this->pass($anchors, $items, $used);
            if ($next === $items) {
                return $items;
            }
            $items = $next;
        }
        throw new RuntimeException('The generated puzzles did not settle after '.self::PASSES.' passes.');
    }

    /**
     * @param  array<string, list<Anchor>>  $anchors
     * @param  array<mixed>  $previous
     * @param  array<string, true>  $used
     * @return list<Item>
     */
    private function pass(array $anchors, array $previous, array $used): array
    {
        /** @var array<string, Selected> $selected by key */
        $selected = [];
        $count = array_fill_keys(self::KINDS, 0);
        $perAnchor = [];
        $taken = [];
        $add = function (string $kind, string $key, array $anchor, array $columns) use (&$selected, &$count, &$perAnchor, &$taken, $used): bool {
            $with = $selected;
            $with[$key] = ['anchor' => $anchor, 'columns' => $columns];
            ksort($with, SORT_STRING);
            if ($this->firstClues($with, $used) === null) {
                return false;
            }
            $selected = $with;
            $count[$kind]++;
            $perAnchor[$anchor['id']] = ($perAnchor[$anchor['id']] ?? 0) + 1;
            foreach ($columns as $column) {
                $taken[$anchor['id']][$column['id']] = true;
            }

            return true;
        };

        foreach ($this->kept($anchors, $previous) as $key => [$kind, $anchor, $columns]) {
            if (array_filter($columns, fn (array $column) => isset($taken[$anchor['id']][$column['id']])) === []) {
                $add($kind, $key, $anchor, $columns);
            }
        }

        foreach (self::KINDS as $kind) {
            $cap = $this->caps[$kind] ?? 0;
            foreach ($anchors[$kind] as $anchor) {
                if ($count[$kind] >= $cap) {
                    break;
                }
                $group = [];
                foreach ($anchor['answers'] as $answer) {
                    if ($count[$kind] >= $cap || ($perAnchor[$anchor['id']] ?? 0) >= ($this->perAnchor[$kind] ?? 0)) {
                        break;
                    }
                    if (isset($taken[$anchor['id']][$answer])) {
                        continue;
                    }
                    $column = $this->column($anchor, $answer);
                    if ($column === null || $this->namedIn($column, $group)) {
                        continue;
                    }
                    $group[] = $column;
                    if (count($group) < self::ANSWERS) {
                        continue;
                    }
                    $columns = $this->byNumber($group);
                    $key = $this->key($kind, $anchor, $columns);
                    if (mb_strlen($key) <= self::KEY_MAX && ! isset($selected[$key]) && $add($kind, $key, $anchor, $columns)) {
                        $group = [];
                    } else {
                        array_pop($group);
                    }
                }
            }
        }

        $first = $this->firstClues($selected, $used) ?? throw new RuntimeException('A selected puzzle has no clue A1 of its own.');
        $items = [];
        foreach ($selected as $key => $puzzle) {
            $items[] = $this->item($key, $puzzle, $first[$key]);
        }

        return $items;
    }

    /**
     * The previous items that still stand: the anchor exists, its link holds for the four answers, each carries a column,
     * and the key is the same.
     *
     * @param  array<string, list<Anchor>>  $anchors
     * @param  array<mixed>  $previous
     * @return array<string, array{string, Anchor, list<Column>}> by key, sorted
     */
    private function kept(array $anchors, array $previous): array
    {
        $ids = [];
        foreach ($this->facts->entities as $id => $entity) {
            $ids[$entity['qid']] = $id;
        }
        $byKey = [];
        foreach ($anchors as $kind => $list) {
            foreach ($list as $anchor) {
                $byKey[$kind][$anchor['key']][] = $anchor;
            }
        }

        $kept = [];
        foreach ($previous as $item) {
            $key = is_array($item) ? ($item['key'] ?? null) : null;
            if (! is_string($key) || ! is_array($item['columns'] ?? null) || count($item['columns']) !== self::ANSWERS) {
                continue;
            }
            $answers = [];
            foreach ($item['columns'] as $column) {
                $qid = is_array($column) ? ($column['answer'] ?? null) : null;
                if (is_string($qid) && isset($ids[$qid])) {
                    $answers[$ids[$qid]] = true;
                }
            }
            if (count($answers) !== self::ANSWERS) {
                continue;
            }
            foreach (self::KINDS as $kind) {
                if (! str_starts_with($key, "{$kind}-")) {
                    continue;
                }
                $anchorKey = (string) preg_replace('/(-q\d+){'.self::ANSWERS.'}$/', '', mb_substr($key, mb_strlen($kind) + 1));
                foreach ($byKey[$kind][$anchorKey] ?? [] as $anchor) {
                    if (array_diff(array_keys($answers), $anchor['answers']) !== []) {
                        continue;
                    }
                    $columns = [];
                    foreach (array_keys($answers) as $answer) {
                        $column = $this->column($anchor, $answer);
                        if ($column !== null && ! $this->namedIn($column, $columns)) {
                            $columns[] = $column;
                        }
                    }
                    if (count($columns) === self::ANSWERS && $this->key($kind, $anchor, $this->byNumber($columns)) === $key) {
                        $kept[$key] = [$kind, $anchor, $this->byNumber($columns)];
                        break;
                    }
                }
            }
        }
        ksort($kept, SORT_STRING);

        return $kept;
    }

    /**
     * Where each puzzle's clue A1 comes from: walking the puzzles in key order, the first column (in column order) with a
     * clue no earlier puzzle starts with, and that clue. Null when a puzzle has none.
     *
     * @param  array<string, Selected>  $selected  sorted by key
     * @param  array<string, true>  $used
     * @return array<string, array{int, int}>|null by key: the column and the clue
     */
    private function firstClues(array $selected, array $used): ?array
    {
        $first = [];
        foreach ($selected as $key => $puzzle) {
            foreach ($puzzle['columns'] as $i => $column) {
                foreach ($column['clues'] as $j => $clue) {
                    $norm = $this->norms[$clue] ??= TextNormalizer::norm($clue);
                    if (! isset($used[$norm])) {
                        $used[$norm] = true;
                        $first[$key] = [$i, $j];

                        continue 3;
                    }
                }
            }

            return null;
        }

        return $first;
    }

    /**
     * @param  Selected  $puzzle
     * @param  array{int, int}  $first  the column that is shown first and its first clue
     * @return Item
     */
    private function item(string $key, array $puzzle, array $first): array
    {
        $anchor = $puzzle['anchor'];
        $columns = [];
        $retrieved = [];
        foreach ($puzzle['columns'] as $column) {
            $link = $anchor['cites']($column['id']);
            $sources = [];
            foreach ($link as $cite) {
                $sources[$cite['source']['url']] ??= $cite['source'];
            }
            $most = count($sources) + 2;
            foreach ($column['cites'] as $cite) {
                if (count($sources) < $most) {
                    $sources[$cite['source']['url']] ??= $cite['source'];
                }
            }
            foreach ([...$link, ...$column['cites']] as $cite) {
                if ($cite['retrieved'] !== null) {
                    $retrieved[] = $cite['retrieved'];
                }
            }
            $columns[] = [
                'answer' => $this->facts->qid($column['id']),
                'name' => $column['name'],
                'clues' => $column['clues'],
                'extra_aliases' => $column['extra_aliases'],
                'sources' => array_values($sources),
            ];
        }

        [$column, $clue] = $first;
        $shown = $columns[$column];
        $shown['clues'] = [$shown['clues'][$clue], ...array_values(array_diff_key($shown['clues'], [$clue => true]))];
        array_splice($columns, $column, 1);
        array_unshift($columns, $shown);

        $entities = [...array_column($puzzle['columns'], 'id'), ...$anchor['links']];
        $entities = array_values(array_unique($entities));
        usort($entities, fn (int $a, int $b) => $this->facts->entities[$a]['number'] <=> $this->facts->entities[$b]['number']);

        return [
            'key' => $key,
            'difficulty' => Popularity::difficulty(min(array_map($this->facts->sitelinks(...), $entities)), $this->bands),
            'tags' => array_map($this->facts->qid(...), $entities),
            'columns' => $columns,
            'final' => $this->ending($anchor)['final'] ?? throw new RuntimeException("The puzzle {$key} has no final."),
            'facts_as_of' => $retrieved === [] ? null : max($retrieved),
        ];
    }

    /**
     * @param  Anchor  $anchor
     * @return Column|null
     */
    private function column(array $anchor, int $answer): ?array
    {
        if (! array_key_exists($answer, $this->columns[$anchor['id']] ?? [])) {
            $ending = $this->ending($anchor);
            $this->columns[$anchor['id']][$answer] = $ending === null ? null : $this->clues->column($answer, $anchor['excluded'], $ending['words']);
        }

        return $this->columns[$anchor['id']][$answer];
    }

    /**
     * @param  Anchor  $anchor
     * @return Ending|null null when its final is too long for the pack
     */
    private function ending(array $anchor): ?array
    {
        if (! array_key_exists($anchor['id'], $this->endings)) {
            $final = $anchor['final']();
            $this->endings[$anchor['id']] = mb_strlen($final['text']) > self::FINAL_MAX ? null : [
                'final' => $final,
                'words' => WordFilter::words($final['text'], ...$final['accept'], ...array_merge([], ...$final['keyword_groups'])),
            ];
        }

        return $this->endings[$anchor['id']];
    }

    /**
     * @param  Column  $column
     * @param  list<Column>  $columns
     */
    private function namedIn(array $column, array $columns): bool
    {
        $norm = TextNormalizer::norm($column['name']);

        return array_filter($columns, fn (array $other) => TextNormalizer::norm($other['name']) === $norm) !== [];
    }

    /**
     * @param  list<Column>  $columns
     * @return list<Column> by QID number
     */
    private function byNumber(array $columns): array
    {
        usort($columns, fn (array $a, array $b) => $this->facts->entities[$a['id']]['number'] <=> $this->facts->entities[$b['id']]['number']);

        return $columns;
    }

    /**
     * @param  Anchor  $anchor
     * @param  list<Column>  $columns  by QID number
     */
    private function key(string $kind, array $anchor, array $columns): string
    {
        $answers = array_map(fn (array $column) => $this->lower($column['id']), $columns);

        return implode('-', [$kind, $anchor['key'], ...$answers]);
    }

    private function lower(int $id): string
    {
        return mb_strtolower($this->facts->qid($id));
    }

    /** @return list<Anchor> the anchors of a kind that have enough answers */
    private function anchors(string $kind): array
    {
        return match ($kind) {
            'club' => $this->clubAnchors(),
            'nation-players' => $this->nationAnchors($kind, $this->facts->people, 'people'),
            'nation-clubs' => $this->nationAnchors($kind, $this->facts->clubs, 'clubs'),
            'nation-stadiums' => $this->nationAnchors($kind, $this->facts->stadiums, 'stadiums'),
            'winners' => $this->winnerAnchors(),
            'squad' => $this->squadAnchors(),
            'born' => $this->bornAnchors(),
            'two-clubs' => $this->twoClubAnchors(),
            'founded' => $this->foundedAnchors(),
            'shirt' => $this->shirtAnchors(),
            default => throw new RuntimeException("Unknown link kind {$kind}."),
        };
    }

    /**
     * @param  list<int>  $answers  the entities the link holds for
     * @param  Closure(int): list<Cite>  $cites  the link's sources of an answer
     * @param  list<int>  $links  the entities the link names
     * @param  list<string>  $excluded  the ids of the clue facts that are the link
     * @param  Closure(): FinalAnswer  $final
     * @param  list<int|string>|null  $order  null: by the best known answer, then the key
     * @return list<Anchor> the anchor, or nothing when it has too few answers
     */
    private function anchor(string $kind, string $key, array $answers, Closure $cites, array $links, array $excluded, Closure $final, ?array $order = null): array
    {
        if (count($answers) < self::ANSWERS) {
            return [];
        }
        usort($answers, $this->facts->compare(...));

        return [[
            'id' => "{$kind}|{$key}",
            'key' => $key,
            'order' => $order ?? [-$this->facts->sitelinks($answers[0]), $key],
            'answers' => $answers,
            'links' => $links,
            'excluded' => array_fill_keys($excluded, true),
            'cites' => $cites,
            'final' => $final,
        ]];
    }

    /**
     * The link of an entity column of the answers ("born in", "founded in").
     *
     * @return Closure(int): list<Cite>
     */
    private function columnCites(string $table, string $column): Closure
    {
        return fn (int $answer) => [ClueBuilder::cite(null, $table, null, $this->facts->qid($answer), $column)];
    }

    /** @return list<int|string> the order of an anchor that is an entity: the better known first */
    private function entityOrder(int $id): array
    {
        return [-$this->facts->sitelinks($id), $this->lower($id)];
    }

    /** @return list<int> the eligible entities of a kind */
    private function ofKind(EntityKind $kind): array
    {
        return array_keys(array_filter($this->facts->entities, fn (array $entity) => $entity['kind'] === $kind));
    }

    /** @return list<Anchor> */
    private function clubAnchors(): array
    {
        $anchors = [];
        foreach ($this->ofKind(EntityKind::Club) as $club) {
            $players = $this->clues->playersOf($club);
            if (count($players) < self::ANSWERS || ! $this->keyable($club)) {
                continue;
            }
            array_push($anchors, ...$this->anchor(
                'club', $this->lower($club), $players, fn (int $person) => [$this->clues->spellCite($person, $club)],
                [$club], ["c:{$club}"], fn () => $this->teamFinal($club), $this->entityOrder($club),
            ));
        }

        return $anchors;
    }

    /**
     * @param  array<int, array{nation_id: int|null}>  $rows  the people, clubs or stadiums
     * @return list<Anchor>
     */
    private function nationAnchors(string $kind, array $rows, string $table): array
    {
        $byNation = [];
        foreach ($rows as $id => $row) {
            if ($row['nation_id'] !== null) {
                $byNation[$row['nation_id']][] = $id;
            }
        }
        $anchors = [];
        foreach ($byNation as $nation => $answers) {
            if (count($answers) >= self::ANSWERS && $this->keyable($nation)) {
                array_push($anchors, ...$this->anchor(
                    $kind, $this->lower($nation), $answers, $this->columnCites($table, 'nation_id'),
                    [$nation], ["n:{$nation}"], fn () => $this->teamFinal($nation), $this->entityOrder($nation),
                ));
            }
        }

        return $anchors;
    }

    /** @return list<Anchor> */
    private function winnerAnchors(): array
    {
        $rows = [];
        foreach ($this->facts->honours as $honour) {
            $winner = $honour['winner'];
            $kind = $this->facts->kind($winner);
            if ($kind !== EntityKind::Club && ! ($kind === EntityKind::NationalTeam && isset($this->facts->nationalTeams[$winner]))) {
                continue;
            }
            // The latest title is cited.
            $current = $rows[$honour['competition']][$winner] ?? null;
            if ($current === null || [-$honour['year'], $honour['ref']] < [-$current['year'], $current['ref']]) {
                $rows[$honour['competition']][$winner] = $honour;
            }
        }
        $anchors = [];
        foreach ($rows as $competition => $winners) {
            if (! $this->facts->has($competition) || ! isset(FinalBuilder::COMPETITION_KEYS[$this->facts->qid($competition)])) {
                continue;
            }
            $cites = fn (int $winner) => [ClueBuilder::cite($winners[$winner]['ref'], 'honours', $winners[$winner]['retrieved'], $this->facts->qid($winner), 'winner_id')];
            array_push($anchors, ...$this->anchor(
                'winners', $this->lower($competition), array_keys($winners), $cites, [$competition], [],
                fn () => FinalBuilder::winners($this->facts->qid($competition), $this->facts->entities[$competition]['name']),
                $this->entityOrder($competition),
            ));
        }

        return $anchors;
    }

    /** @return list<Anchor> a squad is the people of one team at one edition; the squads that won it come first */
    private function squadAnchors(): array
    {
        $squads = [];
        foreach ($this->facts->squads as $row) {
            $squads["{$row['edition']}|{$row['team']}"][$row['person']] = $row;
        }
        $won = [];
        foreach ($this->facts->honours as $honour) {
            $won["{$honour['edition']}|{$honour['winner']}"] = true;
        }

        $anchors = [];
        foreach ($squads as $squad => $rows) {
            [$edition, $team] = array_map(intval(...), explode('|', $squad));
            $competition = isset($this->facts->editions[$edition]) ? $this->facts->editions[$edition]['competition_id'] : null;
            if (count($rows) < self::ANSWERS || ! $this->facts->has($competition) || ! $this->isTeam($team)
                || ! isset(FinalBuilder::COMPETITION_KEYS[$this->facts->qid((int) $competition)])) {
                continue;
            }
            $final = fn () => FinalBuilder::squad(
                $this->facts->shown($team), $this->pairKeys($team), $this->facts->entities[$edition]['name'],
                $this->facts->editions[$edition]['year'], $this->facts->qid((int) $competition),
            );
            $key = $this->lower($edition).'-'.$this->lower($team);
            $order = [isset($won[$squad]) ? 0 : 1, -min($this->facts->sitelinks($edition), $this->facts->sitelinks($team)), $key];
            array_push($anchors, ...$this->anchor(
                'squad', $key, array_keys($rows), fn (int $person) => [$this->squadCite($rows[$person])],
                [$edition, $team], $this->teamNationFact($team), $final, $order,
            ));
        }

        return $anchors;
    }

    /** @return list<Anchor> */
    private function shirtAnchors(): array
    {
        $shirts = [];
        foreach ($this->facts->squads as $row) {
            if ($row['shirt'] === null) {
                continue;
            }
            $key = "{$row['team']}|{$row['shirt']}";
            // The latest squad in which the player wore it is cited.
            $current = $shirts[$key][$row['person']] ?? null;
            if ($current === null || $this->later($row, $current)) {
                $shirts[$key][$row['person']] = $row;
            }
        }

        $anchors = [];
        foreach ($shirts as $shirt => $rows) {
            [$team, $number] = array_map(intval(...), explode('|', $shirt));
            if (count($rows) < self::ANSWERS || ! $this->isTeam($team)) {
                continue;
            }
            array_push($anchors, ...$this->anchor(
                'shirt', $this->lower($team)."-{$number}", array_keys($rows), fn (int $person) => [$this->squadCite($rows[$person])],
                [$team], $this->teamNationFact($team), fn () => FinalBuilder::shirt($number, $this->facts->shown($team)),
            ));
        }

        return $anchors;
    }

    /**
     * @param  SquadFact  $row
     * @param  SquadFact  $than
     */
    private function later(array $row, array $than): bool
    {
        $year = fn (array $squad) => $this->facts->editions[$squad['edition']]['year'] ?? 0;

        return [-$year($row), $row['ref']] < [-$year($than), $than['ref']];
    }

    /**
     * @param  SquadFact  $row
     * @return Cite
     */
    private function squadCite(array $row): array
    {
        return ClueBuilder::cite($row['ref'], 'squads', $row['retrieved'], $this->facts->qid($row['person']), 'person_id');
    }

    /** Whether a squad team can be named: a club, or a national team of an eligible nation. */
    private function isTeam(int $team): bool
    {
        return match ($this->facts->kind($team)) {
            EntityKind::Club => $this->keyable($team),
            EntityKind::NationalTeam => ($nation = $this->facts->nationOfTeam($team)) !== null && $this->keyable($nation),
            default => false,
        };
    }

    /** @return list<string> the clue fact that would name the team's nation */
    private function teamNationFact(int $team): array
    {
        $nation = $this->facts->kind($team) === EntityKind::Club ? ($this->facts->clubs[$team]['nation_id'] ?? null) : $this->facts->nationOfTeam($team);

        return $nation === null ? [] : ["n:{$nation}"];
    }

    /** @return list<Anchor> */
    private function bornAnchors(): array
    {
        $born = [];
        foreach ($this->facts->people as $id => $person) {
            if ($person['born_year'] !== null && $person['position'] !== null) {
                $born["{$person['born_year']}-{$person['position']}"][] = $id;
            }
        }
        $anchors = [];
        foreach ($born as $key => $answers) {
            [$year, $position] = explode('-', $key, 2);
            array_push($anchors, ...$this->anchor(
                'born', $key, $answers, $this->columnCites('people', 'born_year'), [], ["p:{$position}", "y:{$year}"],
                fn () => FinalBuilder::born(Position::from($position), (int) $year),
            ));
        }

        return $anchors;
    }

    /** @return list<Anchor> */
    private function twoClubAnchors(): array
    {
        $pairs = [];
        foreach (array_keys($this->facts->people) as $person) {
            $clubs = $this->clues->clubsOf($person);
            usort($clubs, fn (int $a, int $b) => $this->facts->entities[$a]['number'] <=> $this->facts->entities[$b]['number']);
            foreach ($clubs as $i => $a) {
                foreach (array_slice($clubs, $i + 1) as $b) {
                    $pairs["{$a}|{$b}"][] = $person;
                }
            }
        }
        $anchors = [];
        foreach ($pairs as $pair => $people) {
            [$a, $b] = array_map(intval(...), explode('|', $pair));
            if (count($people) < self::ANSWERS || ! $this->keyable($a) || ! $this->keyable($b)) {
                continue;
            }
            $cites = fn (int $person) => [$this->clues->spellCite($person, $a), $this->clues->spellCite($person, $b)];
            $final = fn () => FinalBuilder::twoClubs($this->facts->shown($a), $this->pairKeys($a), $this->facts->shown($b), $this->pairKeys($b));
            $key = $this->lower($a).'-'.$this->lower($b);
            // As well known as the less known of the two.
            $order = [-min($this->facts->sitelinks($a), $this->facts->sitelinks($b)), $key];
            array_push($anchors, ...$this->anchor('two-clubs', $key, $people, $cites, [$a, $b], ["c:{$a}", "c:{$b}"], $final, $order));
        }

        return $anchors;
    }

    /** @return list<Anchor> */
    private function foundedAnchors(): array
    {
        $years = [];
        foreach ($this->facts->clubs as $id => $club) {
            if ($club['founded_year'] !== null && $club['founded_year'] > 0) {
                $years[$club['founded_year']][] = $id;
            }
        }
        $anchors = [];
        foreach ($years as $year => $answers) {
            array_push($anchors, ...$this->anchor(
                'founded', (string) $year, $answers, $this->columnCites('clubs', 'founded_year'), [], ["f:{$year}"],
                fn () => FinalBuilder::founded($year),
            ));
        }

        return $anchors;
    }

    /**
     * Whether a final can name the club or nation: its shown name leaves something to key, and one of its keys is a name
     * as short as the matcher allows for a column guess (at most four words).
     */
    private function keyable(int $id): bool
    {
        return $this->keyable[$id] ??= TextNormalizer::norm($this->facts->shown($id)) !== ''
            && array_filter(
                array_map(trim(...), $this->pairKeys($id)),
                fn (string $name) => $this->matcher->isName($name, [$name]),
            ) !== [];
    }

    /**
     * The final of a shared club or nation. Its other names are keys, and so is a club's name without generic words,
     * however short. A name that is also part of another club's or nation's name ("Milan" in "Inter Milan") counts only
     * as the whole guess.
     *
     * @return FinalAnswer
     */
    private function teamFinal(int $id): array
    {
        ['names' => $names, 'short' => $short, 'except' => $except] = $this->otherNames($id);
        $keyed = [];
        $alone = [];
        foreach ($names as $norm => $name) {
            if ($this->partOfAnother((string) $norm, $id, $except)) {
                $alone[(string) $norm] = $name;
            } else {
                $keyed[(string) $norm] = $name;
            }
        }
        $final = FinalBuilder::team($this->facts->shown($id), array_values($keyed));
        $keys = $final['keyword_groups'][0];
        foreach ($short as $norm) {
            if (isset($keyed[$norm])) {
                $keys = $this->withKey($keys, $norm);
            }
        }
        // What is no key still names the answer when it is all the player types.
        foreach ($keyed as $norm => $name) {
            if (! in_array(" {$norm} ", $keys, true)) {
                $alone[$norm] = $name;
            }
        }
        $accept = array_values($alone);
        sort($accept, SORT_STRING);

        return ['text' => $final['text'], 'accept' => $accept, 'keyword_groups' => [$keys]];
    }

    /**
     * The key group of one team of a squad or a pair of clubs.
     *
     * @return non-empty-list<string>
     */
    private function pairKeys(int $team): array
    {
        $nation = $this->facts->kind($team) === EntityKind::NationalTeam ? $this->facts->nationOfTeam($team) : null;
        $id = $nation ?? $team;
        ['names' => $names, 'short' => $short] = $this->otherNames($id);
        $keys = FinalBuilder::keys($this->facts->shown($id), array_values($names));
        foreach ($short as $norm) {
            if (isset($names[$norm])) {
                $keys = $this->withKey($keys, $norm);
            }
        }

        return $keys;
    }

    /**
     * @param  non-empty-list<string>  $keys
     * @return non-empty-list<string>
     */
    private function withKey(array $keys, string $norm): array
    {
        if (! in_array(" {$norm} ", $keys, true)) {
            $keys[] = " {$norm} ";
            sort($keys, SORT_STRING);
        }

        return $keys;
    }

    /**
     * What else a club or nation is called: every name and alias but the shown one that no other eligible entity has,
     * and the norms that are keys however short: a club's name without generic words when it is long enough to count,
     * and its known short names.
     *
     * @return array{names: array<string, string>, short: list<string>, except: list<int>} names by norm
     */
    private function otherNames(int $id): array
    {
        $short = [];
        if ($this->facts->kind($id) === EntityKind::Nation) {
            $all = $this->facts->nationNames($id);
            // A nation's own national teams carry its names.
            $except = $this->facts->teamsOf($id);
        } else {
            $without = AnswerForms::withoutGeneric($this->facts->entities[$id]['name']);
            $known = $this->facts->kind($id) === EntityKind::Club ? AnswerForms::shortNames($this->facts->qid($id)) : [];
            $all = [$this->facts->entities[$id]['name'], ...$this->facts->aliases($id), ...($without === null ? [] : [$without]), ...$known];
            $except = [];
            $short = array_map(TextNormalizer::norm(...), $known);
            $norm = TextNormalizer::norm($without);
            if (mb_strlen($norm) >= ClueBuilder::SHORT_MIN) {
                $short[] = $norm;
            }
        }

        $shown = TextNormalizer::norm($this->facts->shown($id));
        $names = [];
        foreach ($all as $name) {
            $norm = TextNormalizer::norm($name);
            if ($norm !== '' && $norm !== $shown && ! $this->facts->taken($norm, $id, $except)) {
                $names[$norm] ??= $name;
            }
        }
        ksort($names, SORT_STRING);

        return ['names' => $names, 'short' => $short, 'except' => $except];
    }

    /**
     * Whether the words of a name stand inside a longer name of another eligible team (for a club) or nation.
     *
     * @param  list<int>  $except
     */
    private function partOfAnother(string $norm, int $id, array $except): bool
    {
        $sort = $this->facts->kind($id) === EntityKind::Nation ? 'nation' : 'team';
        if (! isset($this->nameParts[$sort])) {
            $this->nameParts[$sort] = [];
            $kinds = $sort === 'nation' ? [EntityKind::Nation] : [EntityKind::Club, EntityKind::NationalTeam];
            foreach ($this->facts->entities as $other => $entity) {
                if (! in_array($entity['kind'], $kinds, true)) {
                    continue;
                }
                foreach ($this->facts->aliasNorms($other) as $name) {
                    $words = explode(' ', $name);
                    for ($from = 0; $from < count($words); $from++) {
                        for ($length = 1; $from + $length <= count($words); $length++) {
                            if ($length < count($words)) {
                                $this->nameParts[$sort][implode(' ', array_slice($words, $from, $length))][$other] = true;
                            }
                        }
                    }
                }
            }
        }

        return array_diff(array_keys($this->nameParts[$sort][$norm] ?? []), [$id, ...$except]) !== [];
    }
}
