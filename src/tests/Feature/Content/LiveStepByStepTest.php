<?php

use App\Catalogue\Identity\NameForms;
use App\Content\Drafting\Datasets;
use App\Content\Generation\StepAliases;
use App\Content\Generation\StepByStepFile;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;

// The committed Step by Step puzzles: the generated file (database/content/step-by-step-generated.json), which
// db:seed syncs on every deploy, beside the hand-written ones of step_by_step.json. Checked against the committed
// catalogue snapshot and the pack's entities, without loading either into the database.

const LIVE_STEPS_KINDS = ['player' => 'person', 'club' => 'club', 'nation' => 'nation', 'stadium' => 'stadium', 'competition' => 'competition'];

/** The entity files of the snapshot a puzzle may name an entity of, with their entity kind. */
const LIVE_STEPS_SNAPSHOT = [
    'nations' => 'nation', 'stadiums' => 'stadium', 'clubs' => 'club', 'national_teams' => 'national_team',
    'competitions' => 'competition', 'people' => 'person',
];

/** @return list<array<string, mixed>> a pack file, decoded on its own */
function liveStepsFile(string $name): array
{
    static $files = [];

    return $files[$name] ??= json_decode((string) file_get_contents(database_path("content/$name.json")), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<array<string, mixed>> the generated items */
function liveStepsGenerated(): array
{
    return liveStepsFile('step-by-step-generated');
}

/** @return array<string, array<string, mixed>> the pack's entities by QID */
function liveStepsPack(): array
{
    return array_column(liveStepsFile('entities'), null, 'qid');
}

/**
 * Kind and name of every entity either file names, by QID: the pack's own for its entities, else the snapshot's. A
 * person also has the snapshot's nation.
 *
 * @return array<string, array{kind: string, name: string, nation: string|null}>
 */
function liveStepsEntities(): array
{
    static $entities = null;

    if ($entities !== null) {
        return $entities;
    }

    $wanted = [];
    foreach ([...liveStepsGenerated(), ...liveStepsFile('step_by_step')] as $item) {
        foreach ([$item['answer'], ...$item['tags']] as $qid) {
            $wanted[$qid] = true;
        }
    }

    $entities = [];
    foreach (LIVE_STEPS_SNAPSHOT as $file => $kind) {
        // people.jsonl is large: read line by line, keeping only what is named.
        $handle = fopen(database_path("catalogue/$file.jsonl"), 'rb');
        while (($line = fgets($handle)) !== false) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (isset($wanted[$row['qid']])) {
                $entities[$row['qid']] = ['kind' => $kind, 'name' => $row['name'], 'nation' => $kind === 'person' ? $row['nation'] : null];
            }
        }
        fclose($handle);
    }
    foreach (liveStepsPack() as $qid => $entity) {
        $entities[$qid] = ['kind' => $entity['kind'], 'name' => $entity['name'], 'nation' => $entities[$qid]['nation'] ?? null];
    }

    return $entities;
}

/**
 * @param  list<string>  $qids
 * @return array<string, array<string, mixed>> the snapshot's rows of one entity file, by QID
 */
function liveStepsRows(string $file, array $qids): array
{
    $wanted = array_flip($qids);
    $rows = [];
    // Read line by line: people.jsonl is large.
    $handle = fopen(database_path("catalogue/$file.jsonl"), 'rb');
    while (($line = fgets($handle)) !== false) {
        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (isset($wanted[$row['qid']])) {
            $rows[$row['qid']] = $row;
        }
    }
    fclose($handle);

    return $rows;
}

/** @return list<array<string, mixed>> the generated items of one kind */
function liveStepsOfKind(string $kind): array
{
    return array_values(array_filter(liveStepsGenerated(), fn (array $item): bool => $item['kind'] === $kind));
}

/**
 * The spellings a round of the puzzle accepts after db:seed: the stored aliases of the answer, which are its name and,
 * for an entity of the pack, the pack's aliases (the snapshot gives no other), and the puzzle's extra ones.
 *
 * @param  array<string, mixed>  $item
 * @return list<string> as norm() gives them
 */
function liveStepsAccepted(array $item): array
{
    $pack = liveStepsPack()[$item['answer']] ?? null;
    $aliases = array_map(fn (string|array $alias): string => is_array($alias) ? $alias['alias'] : $alias, $pack['aliases'] ?? []);
    $spellings = [liveStepsEntities()[$item['answer']]['name'], ...$aliases, ...$item['extra_aliases']];

    return array_values(array_unique(array_map(TextNormalizer::norm(...), $spellings)));
}

/** Whether a round of the puzzle takes the guess. */
function liveStepsTakes(array $item, string $guess): bool
{
    return (new AnswerMatcher)->isName(TextNormalizer::norm($guess), liveStepsAccepted($item));
}

/** Whether the player's family name comes first: the puzzle's tags or the player's nation write names so. */
function liveStepsFamilyFirst(array $item): bool
{
    return array_intersect([liveStepsEntities()[$item['answer']]['nation'], ...$item['tags']], StepAliases::FAMILY_FIRST) !== [];
}

/** @return list<string> the words of the clue that, in a row of at most four, a round takes as a guess */
function liveStepsGiveaways(array $item, string $clue): array
{
    $words = NameForms::tokens($clue);
    $accepted = liveStepsAccepted($item);
    $matcher = new AnswerMatcher;
    $taken = [];

    for ($start = 0; $start < count($words); $start++) {
        for ($length = 1; $length <= min(4, count($words) - $start); $length++) {
            $guess = implode(' ', array_slice($words, $start, $length));
            if (array_any($accepted, fn (string $spelling): bool => abs(mb_strlen($spelling) - mb_strlen($guess)) <= 2 && $matcher->near($guess, $spelling))) {
                $taken[] = $guess;
            }
        }
    }

    return $taken;
}

it('holds at least 600 generated puzzles', function () {
    expect(count(liveStepsGenerated()))->toBeGreaterThanOrEqual(600);
});

it('holds at least one generated puzzle of every kind', function (string $kind) {
    expect(array_filter(liveStepsGenerated(), fn (array $item): bool => $item['kind'] === $kind))->not->toBeEmpty();
})->with(array_keys(LIVE_STEPS_KINDS));

it('has no format error and is encoded as the command writes it', function () {
    $file = StepByStepFile::load(database_path('content'));

    expect($file->errors())->toBe([])
        ->and(StepByStepFile::encode($file->items()))
        ->toBe((string) file_get_contents(database_path('content/'.StepByStepFile::FILE)));
});

it('names answers and tags of the snapshot or the pack, each answer with the kind and name of its item', function () {
    $entities = liveStepsEntities();
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        $answer = $entities[$item['answer']] ?? null;
        if ($answer === null || [$answer['kind'], $answer['name']] !== [LIVE_STEPS_KINDS[$item['kind']], $item['name']]) {
            $errors[] = "{$item['key']}: answer ".json_encode($answer);
        }
        foreach ($item['tags'] as $tag) {
            if (! isset($entities[$tag])) {
                $errors[] = "{$item['key']}: unknown tag $tag";
            }
        }
    }

    expect($errors)->toBe([]);
});

it('has no answer in both files', function () {
    expect(array_values(array_intersect(array_column(liveStepsGenerated(), 'answer'), array_column(liveStepsFile('step_by_step'), 'answer'))))->toBe([]);
});

it('starts no two puzzles of either file with the same first step', function () {
    $firsts = array_map(
        fn (array $item): string => TextNormalizer::norm($item['steps'][0]['text']),
        [...liveStepsFile('step_by_step'), ...liveStepsGenerated()],
    );

    expect(array_filter(array_count_values($firsts), fn (int $count): bool => $count > 1))->toBe([]);
});

it('gives every puzzle of either file 7 clues, none empty and no two alike after normalising', function () {
    $errors = [];

    foreach ([...liveStepsFile('step_by_step'), ...liveStepsGenerated()] as $item) {
        $norms = array_map(fn (array $step): string => TextNormalizer::norm($step['text']), $item['steps']);
        if (count($norms) !== 7 || in_array('', $norms, true) || count(array_unique($norms)) !== 7) {
            $errors[] = $item['key'];
        }
    }

    expect($errors)->toBe([]);
});

it('cites every generated clue with a Wikidata page or a file of a catalogue source at its pinned commit', function () {
    $pages = ['https://www\.wikidata\.org/wiki/Q[1-9][0-9]*'];
    foreach (Datasets::SHAS as $repository => $sha) {
        if (str_starts_with($repository, 'openfootball/') || $repository === Datasets::MARTJ42) {
            $pages[] = preg_quote("https://github.com/$repository/blob/$sha/", '#').'.+';
        }
    }
    $page = '#^(?:'.implode('|', $pages).')$#D';
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        foreach ($item['steps'] as $step) {
            if ($step['sources'] === [] || ! array_all($step['sources'], fn (array $source): bool => preg_match($page, $source['url']) === 1)) {
                $errors[] = "{$item['key']}: {$step['text']}";
            }
        }
    }

    expect($errors)->toBe([]);
});

it('can be solved: a guess of one of its accepted spellings is taken for every generated puzzle', function () {
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        if (! array_any(liveStepsAccepted($item), fn (string $spelling): bool => liveStepsTakes($item, $spelling))) {
            $errors[] = "{$item['key']}: {$item['name']}";
        }
    }

    expect($errors)->toBe([]);
});

it('gives no answer away: no generated clue holds a word of its names or words the round takes as a guess', function () {
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        $answerWords = StepAliases::answerWords(liveStepsAccepted($item));
        foreach ($item['steps'] as $step) {
            $given = [...array_intersect(NameForms::tokens($step['text']), $answerWords), ...liveStepsGiveaways($item, $step['text'])];
            if ($given !== []) {
                $errors[] = "{$item['key']}: {$step['text']} (".implode(', ', array_unique($given)).')';
            }
        }
    }

    expect($errors)->toBe([]);
});

it('accepts the family name of every generated player and none of the other words of the name', function () {
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        if ($item['kind'] !== 'player') {
            continue;
        }
        $family = StepAliases::familyName($item['name'], liveStepsFamilyFirst($item));

        if ($family === null) {
            // A name of one word, or of one word and a suffix such as "Júnior": there is no family name to add.
            if ($item['extra_aliases'] !== []) {
                $errors[] = "{$item['key']}: {$item['name']} has an extra alias without a family name";
            }

            continue;
        }

        // The family name is the extra alias, unless it is a stored spelling already (a pack entity's alias).
        if (! in_array($item['extra_aliases'], [[], [$family]], true) || ! liveStepsTakes($item, $family)) {
            $errors[] = "{$item['key']}: {$item['name']} does not accept \"$family\"";
        }
        foreach (array_diff(explode(' ', $item['name']), explode(' ', $family)) as $word) {
            if (liveStepsTakes($item, $word)) {
                $errors[] = "{$item['key']}: {$item['name']} accepts \"$word\"";
            }
        }
    }

    expect($errors)->toBe([]);
});

it('accepts neither FC for a generated club nor Stadium for a generated stadium', function () {
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        $word = ['club' => 'FC', 'stadium' => 'Stadium'][$item['kind']] ?? null;
        if ($word !== null && liveStepsTakes($item, $word)) {
            $errors[] = "{$item['key']}: {$item['name']} accepts \"$word\"";
        }
    }

    expect($errors)->toBe([]);
});

it('accepts the family name of every hand-written player puzzle', function () {
    $players = array_values(array_filter(liveStepsFile('step_by_step'), fn (array $item): bool => liveStepsEntities()[$item['answer']]['kind'] === 'person'));
    $errors = [];

    foreach ($players as $item) {
        $name = liveStepsEntities()[$item['answer']]['name'];
        $family = StepAliases::familyName($name, liveStepsFamilyFirst($item));
        if ($family !== null && ! liveStepsTakes($item, $family)) {
            $errors[] = "{$item['key']}: $name does not accept \"$family\"";
        }
    }

    expect($players)->not->toBeEmpty()
        ->and($errors)->toBe([]);
});

it('answers no stadium without a capacity or an opened year', function () {
    $items = liveStepsOfKind('stadium');
    $stadiums = liveStepsRows('stadiums', array_column($items, 'answer'));
    $errors = [];

    foreach ($items as $item) {
        $stadium = $stadiums[$item['answer']];
        if (! ($stadium['capacity'] > 0) && $stadium['opened_year'] === null) {
            $errors[] = "{$item['key']}: {$item['name']}";
        }
    }

    expect($errors)->toBe([]);
});

// editions.jsonl misses the 1999-2000 Champions League: a number of titles or a total over its editions would be short.
it('states no number of titles and names the Champions League only by one season', function () {
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        foreach ($item['steps'] as $step) {
            $counted = preg_match('/\b(?:twice|thrice|[0-9]+ (?:times|titles?|trophies|Champions Leagues?|European Cups?))\b/i', $step['text']) === 1;
            $unseasoned = str_contains($step['text'], 'Champions League')
                && preg_match('/\b[0-9]{4}-(?:[0-9]{2}|2000) UEFA Champions League\b/', $step['text']) !== 1;
            if ($counted || $unseasoned) {
                $errors[] = "{$item['key']}: {$step['text']}";
            }
        }
    }

    expect($errors)->toBe([]);
});

it('states no goal count that cannot be true of the player', function () {
    $items = liveStepsOfKind('player');
    $people = liveStepsRows('people', array_column($items, 'answer'));
    $checked = 0;
    $errors = [];

    foreach ($items as $item) {
        $person = $people[$item['answer']];
        $spells = array_column($person['spells'], null, 'ref');
        foreach ($item['steps'] as $step) {
            if (preg_match('/^Scored ([0-9,]+) (?:league )?goals? (for|at) /', $step['text'], $match) !== 1) {
                continue;
            }
            $checked++;
            $goals = (int) str_replace(',', '', $match[1]);
            $keeper = $person['position'] === 'goalkeeper' && $goals > 5;
            if ($match[2] === 'at') {
                $wrong = $keeper;
            } else {
                preg_match('/q[0-9]+\$[0-9a-z-]+/i', $step['sources'][0]['note'], $ref);
                $apps = $spells[$ref[0] ?? '']['league_apps'] ?? null;
                $wrong = $keeper || $apps === null || $goals > $apps
                    || (in_array($person['position'], ['defender', 'midfielder'], true) && 2 * $goals > $apps);
            }
            if ($wrong) {
                $errors[] = "{$item['key']} ({$person['position']}): {$step['text']}";
            }
        }
    }

    expect($checked)->toBeGreaterThan(0)
        ->and($errors)->toBe([]);
});

it('states no spell longer than 30 years', function () {
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        foreach ($item['steps'] as $step) {
            if (preg_match('/ from ([0-9]{4}) to ([0-9]{4})$/', $step['text'], $years) === 1 && $years[2] - $years[1] > 30) {
                $errors[] = "{$item['key']}: {$step['text']}";
            }
        }
    }

    expect($errors)->toBe([]);
});

it('has at least 100 hand-written puzzles')->todo();
