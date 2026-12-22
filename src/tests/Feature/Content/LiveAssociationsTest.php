<?php

use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Enums\Game;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Illuminate\Support\Str;

// The live Associations content (database/content/associations.json): the verified puzzles of batch 2 (#122) and the
// 40 of batch 3 (#143).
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
 * The headings of a batch (tests/Fixtures/associations-batch-<number>.json) by key, in file order.
 *
 * @return array<string, array<string, mixed>>
 */
function liveAssociationsBatch(int $number): array
{
    return array_column(
        json_decode((string) file_get_contents(base_path("tests/Fixtures/associations-batch-$number.json")), true, flags: JSON_THROW_ON_ERROR),
        null,
        'key',
    );
}

/**
 * The items of associations.json whose key is in the batch 3 fixture, in file order.
 *
 * @return list<array<string, mixed>>
 */
function liveAssociationsBatch3(): array
{
    $keys = array_keys(liveAssociationsBatch(3));

    return array_values(array_filter(liveAssociationsItems(), fn (array $item) => in_array($item['key'], $keys, true)));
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

it('holds the batch 2 puzzles, then the 40 of batch 3 (#143), and none of the content before batch 2', function () {
    $keys = array_column(liveAssociationsItems(), 'key');
    $batch2 = array_keys(liveAssociationsBatch(2));
    $batch3 = array_keys(liveAssociationsBatch(3));

    expect($batch3)->toHaveCount(40);

    $inBatch2 = array_values(array_intersect($keys, $batch2));
    $positions = array_map(fn (string $key) => array_search($key, $keys, true), $batch3);
    $lastBatch2 = $inBatch2 === [] ? -1 : max(array_map(fn (string $key) => array_search($key, $keys, true), $inBatch2));

    expect(count($inBatch2))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(100)
        ->and(array_values(array_intersect($keys, LIVE_ASSOCIATIONS_OLD_KEYS)))->toBe([])
        ->and(array_keys(array_filter(array_count_values($keys), fn (int $times) => $times > 1)))->toBe([])
        // The batch 3 keys are all in the file, in fixture order, one block, after every batch 2 key.
        ->and(in_array(false, $positions, true))->toBeFalse()
        ->and($positions)->toBe(range($positions[0] ?? 0, ($positions[0] ?? 0) + 39))
        ->and($positions[0] ?? -1)->toBeGreaterThan($lastBatch2);
});

it('holds only puzzles of batch 2 or batch 3, with the batch heading as final and its difficulty', function () {
    $batch2 = liveAssociationsBatch(2);
    expect($batch2)->toHaveCount(100);
    $batch3 = liveAssociationsBatch(3);

    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        $heading = $batch2[$item['key']] ?? $batch3[$item['key']] ?? null;
        if ($heading === null) {
            $offenders[] = "{$item['key']} is not a batch 2 or batch 3 key";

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
    $batch = liveAssociationsBatch(2) + liveAssociationsBatch(3);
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

it('gives every batch 3 puzzle the pack fields, a key that is the slug of its final and one facts_as_of', function () {
    $items = liveAssociationsBatch3();
    expect($items)->toHaveCount(40);

    $sorted = function (array $keys): array {
        sort($keys);

        return $keys;
    };

    $offenders = [];
    $dates = [];
    foreach ($items as $item) {
        $key = $item['key'];
        if ($sorted(array_keys($item)) !== $sorted(['key', 'facts_as_of', 'difficulty', 'tags', 'columns', 'final'])) {
            $offenders[] = "$key has the item keys ".implode(', ', array_keys($item));
        }
        foreach ($item['columns'] ?? [] as $i => $column) {
            if ($sorted(array_keys($column)) !== $sorted(['clues', 'answer', 'extra_aliases', 'sources'])) {
                $offenders[] = "$key column ".LIVE_ASSOCIATIONS_COLUMNS[$i].' has the keys '.implode(', ', array_keys($column));
            }
        }
        $final = $item['final'] ?? [];
        if ($sorted(array_keys($final)) !== $sorted(['text', 'accept', 'keyword_groups'])) {
            $offenders[] = "$key final has the keys ".implode(', ', array_keys($final));
        }
        if (count($final['accept'] ?? []) < 2 || count($final['accept'] ?? []) > 4) {
            $offenders[] = "$key final.accept holds ".count($final['accept'] ?? []).' phrasings';
        }
        if (! in_array($item['difficulty'] ?? null, [1, 2, 3], true)) {
            $offenders[] = "$key difficulty is not 1, 2 or 3";
        }
        $slug = mb_trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(Str::ascii((string) ($final['text'] ?? '')))), '-');
        if ($key !== $slug) {
            $offenders[] = "$key is not the slug \"$slug\" of its final";
        }
        if (array_slice($item['tags'] ?? [], 0, 4) !== array_column($item['columns'] ?? [], 'answer')) {
            $offenders[] = "$key tags do not start with the 4 answers in column order";
        }
        $dates[] = $item['facts_as_of'] ?? null;
    }

    if (count(array_unique($dates)) !== 1 || ! is_string($dates[0]) || $dates[0] <= '2026-12-06') {
        $offenders[] = 'facts_as_of is not one date later than 2026-12-06: '.implode(', ', array_unique(array_map('strval', $dates)));
    }

    liveAssociationsExpectNone($offenders);
});

it('cites every Wikipedia source as a revision permalink', function () {
    $offenders = [];
    foreach (liveAssociationsItems() as $item) {
        foreach ($item['columns'] ?? [] as $i => $column) {
            foreach ($column['sources'] ?? [] as $n => $source) {
                $url = (string) ($source['url'] ?? '');
                $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
                if (($host === 'wikipedia.org' || str_ends_with($host, '.wikipedia.org'))
                    && preg_match('#^https://[a-z]+\.wikipedia\.org/w/index\.php\?title=[^&]+&oldid=\d+$#', $url) !== 1) {
                    $offenders[] = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$i].' source '.($n + 1)." is not a revision permalink: $url";
                }
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

/** Keys and first clues (A1) of the 10 puzzles of draft PR #141 (content/easy-associations-batch), which is not merged. */
const LIVE_ASSOCIATIONS_PR_141 = [
    'london-clubs' => 'Founded in 1886 by workers at a munitions factory.',
    'clubs-with-a-bird-on-their-badge' => 'Play at the Estádio da Luz.',
    'clubs-that-play-in-red-and-white-stripes' => 'Only pick players born or trained in the Basque Country.',
    'played-for-a-club-and-later-managed-it' => 'Headbutted Marco Materazzi in the 2006 World Cup final.',
    'goalkeepers-who-scored-a-goal' => 'Played a world-record 1,197 games for São Paulo.',
    'players-famous-for-a-goal-celebration' => 'Born in Funchal, on the island of Madeira.',
    'footballers-who-acted-in-films' => 'Was booked within seconds of kick-off in a 1992 FA Cup tie.',
    'nations-that-hosted-a-world-cup' => 'Team nicknamed Al-Annabi, the Maroons.',
    'clubs-managed-by-jose-mourinho' => 'Play their home games at the Estádio do Dragão.',
    'footballers-with-a-famous-footballing-brother' => 'Spent his whole playing career at Manchester United.',
];

it('repeats no final of another puzzle and no key or A1 of PR #141 in batch 3', function () {
    $items = liveAssociationsItems();
    $pr141Keys = array_keys(LIVE_ASSOCIATIONS_PR_141);
    $pr141A1 = array_map(TextNormalizer::norm(...), array_values(LIVE_ASSOCIATIONS_PR_141));

    $finalsOf = fn (array $item) => array_map(TextNormalizer::norm(...), [$item['final']['text'] ?? '', ...($item['final']['accept'] ?? [])]);

    $offenders = [];
    foreach (liveAssociationsBatch3() as $item) {
        $key = $item['key'];
        if (in_array($key, $pr141Keys, true)) {
            $offenders[] = "$key is a key of PR #141";
        }
        $a1 = TextNormalizer::norm($item['columns'][0]['clues'][0] ?? '');
        if (in_array($a1, $pr141A1, true)) {
            $offenders[] = "$key A1 is an A1 of PR #141";
        }
        foreach ($items as $other) {
            if ($other['key'] === $key) {
                continue;
            }
            if ($a1 !== '' && $a1 === TextNormalizer::norm($other['columns'][0]['clues'][0] ?? '')) {
                $offenders[] = "$key A1 equals the A1 of {$other['key']}";
            }
            foreach (array_intersect(array_unique($finalsOf($item)), $finalsOf($other)) as $shared) {
                $offenders[] = "$key final \"$shared\" is a final or accepted phrasing of {$other['key']}";
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

it('accepts every extra alias and every accept phrasing of batch 3 and rejects a wrong final', function () {
    $entities = liveAssociationsEntities();
    $matcher = new AnswerMatcher;
    expect(liveAssociationsBatch3())->toHaveCount(40);

    $offenders = [];
    foreach (liveAssociationsBatch3() as $item) {
        foreach ($item['columns'] as $i => $column) {
            $entity = $entities[$column['answer']] ?? null;
            if ($entity === null) {
                continue;
            }
            $forms = array_values(array_filter(array_map(TextNormalizer::norm(...), liveAssociationsForms($entity, $column)), fn (string $f) => $f !== ''));
            // A name of more than 4 words can never be typed whole; the aliases carry the short forms.
            $typed = array_map(TextNormalizer::norm(...), $column['extra_aliases']);
            if (count(explode(' ', TextNormalizer::norm($entity['name']))) <= 4) {
                $typed[] = TextNormalizer::norm($entity['name']);
            }
            foreach ($typed as $form) {
                if ($form === '' || ! $matcher->isName($form, $forms)) {
                    $offenders[] = "{$item['key']} column ".LIVE_ASSOCIATIONS_COLUMNS[$i]." rejects \"$form\"";
                }
            }
        }

        $final = $item['final'];
        $wholes = array_map(TextNormalizer::norm(...), [$final['text'], ...$final['accept']]);
        foreach ($wholes as $guess) {
            if (! $matcher->hasKeys($guess, $final['keyword_groups'])) {
                $offenders[] = "{$item['key']} final rejects \"$guess\"";
            }
        }
        if ($matcher->hasKeys('offside trap', $final['keyword_groups']) || in_array('offside trap', $wholes, true)) {
            $offenders[] = "{$item['key']} final accepts the wrong guess \"offside trap\"";
        }
        foreach (LIVE_ASSOCIATIONS_REJECTED_GUESSES[$item['key']] ?? [] as $wrong) {
            if ($matcher->hasKeys(TextNormalizer::norm($wrong), $final['keyword_groups']) || in_array(TextNormalizer::norm($wrong), $wholes, true)) {
                $offenders[] = "{$item['key']} final accepts the wrong guess \"$wrong\"";
            }
        }
    }

    liveAssociationsExpectNone($offenders);
});

/** Plausible wrong finals that a batch 3 puzzle's keyword groups must not accept (review of #143). */
const LIVE_ASSOCIATIONS_REJECTED_GUESSES = [
    'premier-league-title-winning-managers' => ['Foreign Premier League managers', 'Premier League managers'],
    'players-with-a-move-or-role-named-after-them' => ['Players nicknamed after a painter', 'Players with a stadium named after them'],
    'stadiums-that-staged-a-world-cup-final' => ['World Cup semi-final venues', 'Stadiums used at the World Cup finals'],
    'famous-for-what-they-wore-on-the-pitch' => ['Players who wore number 10', 'Players who wore the captains armband'],
];

/** The entities of entities.json before batch 3: the entries from this index on are the new ones. */
const LIVE_ASSOCIATIONS_ENTITIES_BEFORE_BATCH_3 = 385;

/** The catalogue snapshot file of each entity kind that batch 3 may add. */
const LIVE_ASSOCIATIONS_SNAPSHOT_FILES = ['person' => 'people.jsonl', 'club' => 'clubs.jsonl', 'nation' => 'nations.jsonl', 'stadium' => 'stadiums.jsonl'];

it('takes the name of every entity added after batch 2 from the snapshot, with no alias', function () {
    $entities = json_decode((string) file_get_contents(database_path('content/entities.json')), true, flags: JSON_THROW_ON_ERROR);
    $added = array_slice($entities, LIVE_ASSOCIATIONS_ENTITIES_BEFORE_BATCH_3);

    $offenders = [];
    $wanted = [];
    foreach ($added as $entity) {
        $qid = (string) ($entity['qid'] ?? '');
        $kind = $entity['kind'] ?? null;
        if (($entity['aliases'] ?? null) !== []) {
            $offenders[] = "$qid has aliases";
        }
        if (! isset(LIVE_ASSOCIATIONS_SNAPSHOT_FILES[$kind])) {
            $offenders[] = "$qid has the kind ".json_encode($kind);

            continue;
        }
        $wanted[LIVE_ASSOCIATIONS_SNAPSHOT_FILES[$kind]][$qid] = $entity['name'] ?? null;
    }

    foreach ($wanted as $file => $names) {
        $found = [];
        $handle = fopen(database_path("catalogue/$file"), 'rb');
        while (($line = fgets($handle)) !== false) {
            if (preg_match('/^\{"qid":"([^"]+)",/', $line, $m) === 1 && array_key_exists($m[1], $names)) {
                $found[$m[1]] = json_decode($line, true, flags: JSON_THROW_ON_ERROR)['name'] ?? null;
            }
        }
        fclose($handle);

        foreach ($names as $qid => $name) {
            if (! array_key_exists($qid, $found)) {
                $offenders[] = "$qid has no line in $file";
            } elseif ($found[$qid] !== $name) {
                $offenders[] = "$qid name ".json_encode($name).' is not the snapshot name '.json_encode($found[$qid]);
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
