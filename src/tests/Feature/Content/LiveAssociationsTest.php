<?php

use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Enums\Game;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;

// The live Associations content (database/content/associations.json): the verified puzzles of batch 2 (#122).
// The file checks decode the pack on their own, not through ContentPack, so they don't depend on the code they check.
// A failing check prints every offender as "<key> column <A-D> clue <n>".

const LIVE_ASSOCIATIONS_COLUMNS = ['A', 'B', 'C', 'D'];

/** The two keys of the content before batch 2 (git show cdcbf8d:src/database/content/associations.json). */
const LIVE_ASSOCIATIONS_OLD_KEYS = ['dyed-blonde-hair', 'never-won-champions-league'];

/**
 * @return list<array<string, mixed>>
 */
function liveAssociationsItems(): array
{
    return json_decode((string) file_get_contents(database_path('content/associations.json')), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The pack entities by QID.
 *
 * @return array<string, array<string, mixed>>
 */
function liveAssociationsEntities(): array
{
    $entities = json_decode((string) file_get_contents(database_path('content/entities.json')), true, flags: JSON_THROW_ON_ERROR);

    return array_column($entities, null, 'qid');
}

/**
 * Every form of a column's answer: the entity's name and aliases, the column's extra aliases.
 *
 * @param  array<string, mixed>  $entity
 * @param  array<string, mixed>  $column
 * @return list<string>
 */
function liveAssociationsForms(array $entity, array $column): array
{
    return [
        $entity['name'],
        ...array_map(fn (array|string $alias) => is_array($alias) ? $alias['alias'] : $alias, $entity['aliases'] ?? []),
        ...($column['extra_aliases'] ?? []),
    ];
}

/**
 * @param  list<string>  $offenders
 */
function liveAssociationsExpectNone(array $offenders): void
{
    expect($offenders)->toBe([]);
}

it('holds 1 to 100 puzzles and none of the content before batch 2', function () {
    $items = liveAssociationsItems();
    $keys = array_column($items, 'key');

    expect(count($items))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(100)
        ->and(array_values(array_intersect($keys, LIVE_ASSOCIATIONS_OLD_KEYS)))->toBe([])
        ->and(array_keys(array_filter(array_count_values($keys), fn (int $times) => $times > 1)))->toBe([]);
});

it('holds only puzzles of the batch, with the batch heading as final and its difficulty', function () {
    $batch = array_column(
        json_decode((string) file_get_contents(base_path('tests/Fixtures/associations-batch-2.json')), true, flags: JSON_THROW_ON_ERROR),
        null,
        'key',
    );
    expect($batch)->toHaveCount(100);

    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        $heading = $batch[$item['key']] ?? null;
        if ($heading === null) {
            $offenders[] = "{$item['key']} is not a batch 2 key";

            continue;
        }
        if (($item['final']['text'] ?? null) !== $heading['final']) {
            $offenders[] = "{$item['key']} final.text is not \"{$heading['final']}\"";
        }
        if (($item['difficulty'] ?? null) !== $heading['difficulty']) {
            $offenders[] = "{$item['key']} difficulty is not {$heading['difficulty']}";
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('gives every puzzle final.accept, final.keyword_groups and facts_as_of', function () {
    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        $final = $item['final'] ?? [];
        $accept = $final['accept'] ?? [];
        $groups = $final['keyword_groups'] ?? [];
        $asOf = $item['facts_as_of'] ?? null;

        if (! is_array($accept) || $accept === [] || array_filter($accept, fn (mixed $a) => ! is_string($a) || TextNormalizer::norm($a) === '') !== []) {
            $offenders[] = "{$item['key']} final.accept is empty or holds a blank";
        }
        if (! is_array($groups) || $groups === [] || array_filter($groups, fn (mixed $g) => ! is_array($g) || $g === [] || array_filter($g, fn (mixed $k) => ! is_string($k) || mb_trim($k) === '') !== []) !== []) {
            $offenders[] = "{$item['key']} final.keyword_groups is empty or holds an empty group";
        }
        if (! is_string($asOf) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $asOf, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $offenders[] = "{$item['key']} facts_as_of is not a YYYY-MM-DD date";
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('gives every column exactly 4 clues and at least 2 sources with an https url and a note', function () {
    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        $columns = $item['columns'] ?? [];
        if (count($columns) !== 4) {
            $offenders[] = "{$item['key']} has ".count($columns).' columns';
        }
        foreach ($columns as $i => $column) {
            $letter = LIVE_ASSOCIATIONS_COLUMNS[$i] ?? (string) $i;
            $clues = $column['clues'] ?? [];
            if (count($clues) !== 4 || array_filter($clues, fn (mixed $c) => ! is_string($c) || mb_trim($c) === '') !== []) {
                $offenders[] = "{$item['key']} column $letter has ".count($clues).' clues or a blank one';
            }
            $sources = $column['sources'] ?? [];
            if (count($sources) < 2) {
                $offenders[] = "{$item['key']} column $letter has ".count($sources).' sources';
            }
            foreach ($sources as $n => $source) {
                $url = $source['url'] ?? null;
                $note = $source['note'] ?? null;
                if (! is_string($url) || ! str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
                    $offenders[] = "{$item['key']} column $letter source ".($n + 1).' has no https url';
                }
                if (! is_string($note) || mb_trim($note) === '') {
                    $offenders[] = "{$item['key']} column $letter source ".($n + 1).' has no note';
                }
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('resolves every answer and tag in entities.json and tags the four distinct answers', function () {
    $entities = liveAssociationsEntities();

    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        $answers = array_column($item['columns'] ?? [], 'answer');
        $tags = $item['tags'] ?? [];

        if (count($answers) !== 4 || count(array_unique($answers)) !== 4) {
            $offenders[] = "{$item['key']} does not have 4 distinct answers";
        }
        foreach ($answers as $qid) {
            if (! isset($entities[$qid])) {
                $offenders[] = "{$item['key']} answer ".json_encode($qid).' is not in entities.json';
            }
            if (! in_array($qid, $tags, true)) {
                $offenders[] = "{$item['key']} answer ".json_encode($qid).' is not a tag';
            }
        }
        foreach ($tags as $qid) {
            if (! isset($entities[$qid])) {
                $offenders[] = "{$item['key']} tag ".json_encode($qid).' is not in entities.json';
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('has no clue that holds the name of its own column answer', function () {
    $entities = liveAssociationsEntities();

    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        foreach ($item['columns'] ?? [] as $i => $column) {
            $entity = $entities[$column['answer'] ?? ''] ?? null;
            if ($entity === null) {
                continue;
            }
            $forms = liveAssociationsForms($entity, $column);
            if ($entity['kind'] === 'person') {
                $words = explode(' ', TextNormalizer::norm($entity['name']));
                $forms[] = end($words);
            }
            $forms = array_values(array_unique(array_filter(array_map(TextNormalizer::norm(...), $forms), fn (string $f) => $f !== '')));

            foreach ($column['clues'] ?? [] as $n => $clue) {
                $text = ' '.TextNormalizer::norm($clue).' ';
                foreach ($forms as $form) {
                    if (str_contains($text, " $form ")) {
                        $offenders[] = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$i].' clue '.($n + 1)." holds \"$form\"";
                    }
                }
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('has no clue that starts with Later, Then, Afterwards, Also or Next or holds himself or herself', function () {
    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        foreach ($item['columns'] ?? [] as $i => $column) {
            foreach ($column['clues'] ?? [] as $n => $clue) {
                if (preg_match('/^\s*(later|then|afterwards|also|next)\b/iu', $clue) === 1
                    || preg_match('/\b(himself|herself)\b/iu', $clue) === 1) {
                    $offenders[] = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$i].' clue '.($n + 1);
                }
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('has no clue that holds a keyword of its final or is its final', function () {
    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        $final = $item['final'] ?? [];
        $groups = $final['keyword_groups'] ?? [];
        $whole = array_map(TextNormalizer::norm(...), [$final['text'] ?? '', ...($final['accept'] ?? [])]);

        foreach ($item['columns'] ?? [] as $i => $column) {
            foreach ($column['clues'] ?? [] as $n => $clue) {
                $norm = TextNormalizer::norm($clue);
                $where = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$i].' clue '.($n + 1);
                if (in_array($norm, $whole, true)) {
                    $offenders[] = "$where is the final";

                    continue;
                }
                foreach (array_merge(...$groups) as $keyword) {
                    if (str_contains(' '.$norm.' ', $keyword)) {
                        $offenders[] = "$where holds \"$keyword\"";

                        break;
                    }
                }
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('names no final, goal or tournament year in the World Cup final scorers puzzle (#136)', function () {
    $item = array_column(liveAssociationsItems(), null, 'key')['players-who-scored-in-a-world-cup-final'] ?? null;

    $offenders = [];
    foreach ($item['columns'] ?? [] as $i => $column) {
        foreach ($column['clues'] as $n => $clue) {
            if (preg_match('/\b(final|hat-trick|scor\w*|goals?|winner|world cup|1966|1982|2014|2018|2022)\b/iu', $clue) === 1) {
                $offenders[] = 'column '.LIVE_ASSOCIATIONS_COLUMNS[$i].' clue '.($n + 1).": $clue";
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('takes a guess for every column: one form of at most 4 words is accepted', function () {
    $entities = liveAssociationsEntities();
    $matcher = new AnswerMatcher;

    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        foreach ($item['columns'] ?? [] as $i => $column) {
            $entity = $entities[$column['answer'] ?? ''] ?? null;
            if ($entity === null) {
                continue;
            }
            $forms = array_values(array_filter(array_map(TextNormalizer::norm(...), liveAssociationsForms($entity, $column)), fn (string $f) => $f !== ''));
            $taken = array_filter($forms, fn (string $form) => count(explode(' ', $form)) <= 4 && $matcher->isName($form, $forms));
            if ($taken === []) {
                $offenders[] = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$i].' takes no guess';
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

/** The affixes of a club's formal name that a player leaves out: "Celtic F.C." is typed "Celtic". */
const LIVE_ASSOCIATIONS_CLUB_AFFIXES = ['F.C.', 'A.F.C.', 'FC', 'AFC', 'CF', 'S.C.', 'SC', 'AC', 'SD', 'RCD', 'TSG', '1899', '1913', 'Calcio', 'Paulista', 'Balompié'];

/** People whose family name is the first word of the name, by the pack name. */
const LIVE_ASSOCIATIONS_FAMILY_FIRST = ['Park Ji-Sung' => 'Park', 'Son Heung-min' => 'Son', 'Ahn Jung-hwan' => 'Ahn'];

function liveAssociationsStripClub(string $name): string
{
    $affixes = LIVE_ASSOCIATIONS_CLUB_AFFIXES;
    usort($affixes, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
    foreach ($affixes as $affix) {
        $name = (string) preg_replace('/(?<![\w.])'.preg_quote($affix, '/').'(?!\w)/u', '', $name);
    }

    return mb_trim((string) preg_replace('/\s+/u', ' ', $name));
}

it('accepts the short forms a player types: the batch name, a person\'s family name, a club without its affixes', function () {
    $entities = liveAssociationsEntities();
    $batch = array_column(
        json_decode((string) file_get_contents(base_path('tests/Fixtures/associations-batch-2.json')), true, flags: JSON_THROW_ON_ERROR),
        null,
        'key',
    );
    $matcher = new AnswerMatcher;

    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        foreach ($item['columns'] ?? [] as $i => $column) {
            $entity = $entities[$column['answer'] ?? ''] ?? null;
            if ($entity === null) {
                continue;
            }
            $forms = array_values(array_filter(array_map(TextNormalizer::norm(...), liveAssociationsForms($entity, $column)), fn (string $f) => $f !== ''));
            $name = $entity['name'];

            // Each wanted entry is a list of alternatives: one of them has to be accepted.
            $wanted = [];
            $display = mb_trim((string) preg_replace('/\s*\(.*\)/u', '', $batch[$item['key']]['answers'][$i] ?? ''));
            if ($display !== '') {
                $wanted[] = [$display];
            }
            $words = explode(' ', $name);
            if ($entity['kind'] === 'person' && isset(LIVE_ASSOCIATIONS_FAMILY_FIRST[$name])) {
                $wanted[] = [LIVE_ASSOCIATIONS_FAMILY_FIRST[$name]];
            } elseif ($entity['kind'] === 'person' && count($words) > 1) {
                $wanted[] = array_map(fn (int $from) => implode(' ', array_slice($words, $from)), range(1, count($words) - 1));
            }
            if ($entity['kind'] === 'club' && liveAssociationsStripClub($name) !== $name) {
                $wanted[] = [liveAssociationsStripClub($name)];
            }

            foreach ($wanted as $alternatives) {
                $ok = array_filter($alternatives, fn (string $form) => $matcher->isName(TextNormalizer::norm($form), $forms));
                if ($ok === []) {
                    $offenders[] = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$i].' rejects "'.end($alternatives).'"';
                }
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('keeps the answers of a puzzle apart: no form is accepted by two columns or named in another column\'s clue', function () {
    $entities = liveAssociationsEntities();
    $matcher = new AnswerMatcher;

    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        $columns = $item['columns'] ?? [];
        $forms = [];
        foreach ($columns as $i => $column) {
            $entity = $entities[$column['answer'] ?? ''] ?? null;
            $forms[$i] = $entity === null ? [] : array_values(array_unique(array_filter(array_map(TextNormalizer::norm(...), liveAssociationsForms($entity, $column)), fn (string $f) => $f !== '')));
        }
        foreach ($columns as $i => $column) {
            // What the data adds to the entity: a typed form that another column's answer accepts too is a wrong
            // guess marked right.
            foreach (array_map(TextNormalizer::norm(...), $column['extra_aliases'] ?? []) as $form) {
                foreach ($forms as $j => $others) {
                    if ($j !== $i && $form !== '' && $matcher->isName($form, $others)) {
                        $offenders[] = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$i]." form \"$form\" is accepted by column ".LIVE_ASSOCIATIONS_COLUMNS[$j];
                    }
                }
            }
            // A form in another column's clue gives the answer away.
            foreach ($forms[$i] as $form) {
                foreach ($columns as $j => $other) {
                    foreach ($other['clues'] ?? [] as $n => $clue) {
                        if ($j !== $i && str_contains(' '.TextNormalizer::norm($clue).' ', " $form ")) {
                            $offenders[] = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$j].' clue '.($n + 1)." holds \"$form\", a form of column ".LIVE_ASSOCIATIONS_COLUMNS[$i];
                        }
                    }
                }
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

/** Hosts of the derived group (Sources, pack README): they count as one source between them. */
const LIVE_ASSOCIATIONS_DERIVED_HOSTS = ['wikidata.org', 'wikipedia.org', 'github.com', 'githubusercontent.com'];

/** The host a source stands for: an Internet Archive copy counts as its original page. */
function liveAssociationsSourceHost(string $url): string
{
    $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($host === 'web.archive.org' && preg_match('#^/web/\d+[a-z_]*/(https?://.+)$#', (string) parse_url($url, PHP_URL_PATH), $m) === 1) {
        return mb_strtolower((string) parse_url($m[1], PHP_URL_HOST));
    }

    return $host;
}

it('gives every column a source outside Wikipedia, Wikidata and GitHub', function () {
    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        foreach ($item['columns'] ?? [] as $i => $column) {
            $outside = array_filter(
                array_map(fn (array $source) => liveAssociationsSourceHost((string) ($source['url'] ?? '')), $column['sources'] ?? []),
                fn (string $host) => $host !== '' && ! collect(LIVE_ASSOCIATIONS_DERIVED_HOSTS)->contains(fn (string $derived) => $host === $derived || str_ends_with($host, ".$derived")),
            );
            if ($outside === []) {
                $offenders[] = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$i].' cites only the derived group';
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

/**
 * Every string value of a decoded JSON body.
 *
 * @return list<string>
 */
function liveAssociationsLeaves(mixed $json): array
{
    if (is_string($json)) {
        return [$json];
    }

    return is_array($json) ? array_merge(...array_map(liveAssociationsLeaves(...), array_values($json))) : [];
}

it('sends no answer, accepted final or keyword of a live puzzle before it is revealed', function () {
    app(ContentSync::class)->run(ContentPack::load(config('content.path')));
    $entities = liveAssociationsEntities();
    $items = array_column(liveAssociationsItems(), null, 'key');
    expect($items)->not->toBeEmpty();

    foreach (range(1, 3) as $attempt) {
        $game = startSingle('associations');
        $puzzle = puzzleOf($game['id'], Game::Associations);
        $item = $items[$puzzle->label] ?? null;
        expect($item)->not->toBeNull("the picked puzzle {$puzzle->label} is an item of associations.json");

        $secrets = [$item['final']['text'], ...$item['final']['accept'], ...array_merge(...$item['final']['keyword_groups'])];
        $clues = [];
        foreach ($item['columns'] as $column) {
            $secrets = [...$secrets, ...liveAssociationsForms($entities[$column['answer']], $column)];
            $clues = [...$clues, ...array_map(TextNormalizer::norm(...), $column['clues'])];
        }
        $secrets = array_values(array_unique(array_filter(array_map(TextNormalizer::norm(...), $secrets), fn (string $s) => $s !== '')));

        $bodies = [
            'POST /api/single-games' => $game,
            'GET /api/games/{id}' => $this->getJson("/api/games/{$game['id']}")->assertOk()->json(),
        ];
        foreach ($bodies as $name => $body) {
            // A clue is shown once its field is open; it may name another column's answer, so clues are not leaks.
            $leaves = array_values(array_filter(
                array_map(TextNormalizer::norm(...), liveAssociationsLeaves($body)),
                fn (string $leaf) => $leaf !== '' && ! in_array($leaf, $clues, true),
            ));
            $leaks = [];
            foreach ($leaves as $leaf) {
                foreach ($secrets as $secret) {
                    if (str_contains(" $leaf ", " $secret ")) {
                        $leaks[] = "$name of {$puzzle->label} holds \"$secret\" in \"$leaf\"";
                    }
                }
            }

            expect($leaks)->toBe([]);
        }
    }
});
