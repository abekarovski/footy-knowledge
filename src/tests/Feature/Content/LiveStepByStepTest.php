<?php

use App\Catalogue\Identity\NameForms;
use App\Content\Drafting\Datasets;
use App\Content\Generation\PersonClues;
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

/** @return list<array<string, mixed>> the lines of a snapshot file, read line by line */
function liveStepsLines(string $path): array
{
    $rows = [];
    $handle = fopen(database_path("catalogue/$path"), 'rb');
    while (($line = fgets($handle)) !== false) {
        $rows[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }
    fclose($handle);

    return $rows;
}

/** @return array<string, true> the clubs that are a side of a match of a competition other than the World Cup and the Euro */
function liveStepsBigClubs(): array
{
    static $big = null;

    if ($big === null) {
        $big = [];
        $handle = fopen(database_path('catalogue/openfootball/matches.jsonl'), 'rb');
        while (($line = fgets($handle)) !== false) {
            $match = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (! in_array($match['competition'], ['world_cup', 'euro'], true)) {
                $big[$match['home']] = true;
                $big[$match['away']] = true;
            }
        }
        fclose($handle);
    }

    return $big;
}

/**
 * Whether the player of the item passes the pool rule, from the snapshot's people.jsonl: the spells that are not longer
 * than 30 years and do not start before the birth year (the generator also drops a conflicting spell, which the
 * snapshot does not show, so this reads a superset of its spells).
 *
 * @param  array<string, mixed>  $person  a line of people.jsonl
 * @param  array<string, true>  $nationalTeams
 */
function liveStepsPasses(array $person, array $nationalTeams): bool
{
    $born = $person['born'] === null ? null : (int) mb_substr((string) $person['born'], 0, 4);
    $year = fn (mixed $date): ?int => $date === null ? null : (int) mb_substr((string) $date, 0, 4);
    $spells = array_filter($person['spells'], function (array $spell) use ($born, $year): bool {
        [$start, $end] = [$year($spell['start']), $year($spell['end'])];

        return ! ($start !== null && $end !== null && $end - $start > 30) && ($born === null || $start === null || $start >= $born);
    });
    $years = array_filter(array_map(fn (array $spell): ?int => $year($spell['end']) ?? $year($spell['start']), $spells), fn (?int $y): bool => $y !== null);
    $caps = max([0, ...array_map(fn (array $spell): int => isset($nationalTeams[$spell['team']]) ? (int) $spell['league_apps'] : 0, $spells)]);
    $bigClub = array_any($spells, fn (array $spell): bool => isset(liveStepsBigClubs()[$spell['team']]));

    return PersonClues::passes((int) $person['sitelinks'], $years === [] ? null : max($years), $bigClub, $caps, config('content.step_by_step.player'));
}

// The committed file holds 516 generated puzzles (2026-12-06, #119).
it('holds at least 500 generated puzzles', function () {
    expect(count(liveStepsGenerated()))->toBeGreaterThanOrEqual(500);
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

// Generated puzzles may share a first step ("Born in 1987"); a hand-written puzzle's first step is its own.
it('starts no generated puzzle with the first step of a hand-written one', function () {
    $hand = array_map(fn (array $item): string => TextNormalizer::norm($item['steps'][0]['text']), liveStepsFile('step_by_step'));
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        if (in_array(TextNormalizer::norm($item['steps'][0]['text']), $hand, true)) {
            $errors[] = "{$item['key']}: {$item['steps'][0]['text']}";
        }
    }

    expect($hand)->not->toBeEmpty()
        ->and($errors)->toBe([]);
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

it('has no puzzle with more steps of one type than the configured maximum', function () {
    $max = config('content.step_by_step.max_per_type');
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        foreach (array_filter(array_count_values(array_column($item['steps'], 'type')), fn (int $count): bool => $count > $max) as $type => $count) {
            $errors[] = "{$item['key']}: $count steps of type $type";
        }
    }

    expect($max)->toBe(2)
        ->and($errors)->toBe([]);
});

it('states no fact twice in a puzzle', function () {
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        $facts = array_column($item['steps'], 'fact');
        if (in_array('', $facts, true) || count(array_unique($facts)) !== count($facts)) {
            $errors[] = "{$item['key']}: ".implode(', ', $facts);
        }
    }

    expect($errors)->toBe([]);
});

it('orders the steps of every puzzle by rank, hardest first, and never lets a rank descend', function () {
    $errors = [];

    foreach (liveStepsGenerated() as $item) {
        $ranks = array_column($item['steps'], 'rank');
        $sorted = $ranks;
        sort($sorted);
        if ($ranks !== $sorted || min($ranks) < 1) {
            $errors[] = "{$item['key']}: ".implode(' ', $ranks);
        }
    }

    expect($errors)->toBe([]);
});

it('answers a player only when the career reaches the rule: 2000 and a big club or 30 caps, or 90 sitelinks', function () {
    $items = liveStepsOfKind('player');
    $people = liveStepsRows('people', array_column($items, 'answer'));
    $nationalTeams = array_fill_keys(array_column(liveStepsLines('national_teams.jsonl'), 'qid'), true);
    $errors = [];

    foreach ($items as $item) {
        if (! liveStepsPasses($people[$item['answer']], $nationalTeams)) {
            $errors[] = "{$item['key']}: {$item['name']}";
        }
    }

    expect($items)->not->toBeEmpty()
        ->and($errors)->toBe([]);
});

it('answers a stadium only at or above the sitelink floor', function () {
    $items = liveStepsOfKind('stadium');
    $stadiums = liveStepsRows('stadiums', array_column($items, 'answer'));
    $floor = config('content.step_by_step.min_sitelinks.stadium');
    $errors = [];

    foreach ($items as $item) {
        if ($stadiums[$item['answer']]['sitelinks'] < $floor) {
            $errors[] = "{$item['key']}: {$item['name']} {$stadiums[$item['answer']]['sitelinks']}";
        }
    }

    expect($floor)->toBe(45)
        ->and($items)->not->toBeEmpty()
        ->and($errors)->toBe([]);
});

it('rates the Lukoil Arena puzzle medium or hard: its home club does not make it easy', function () {
    $item = array_find(liveStepsGenerated(), fn (array $item): bool => $item['key'] === 'stadium-q1190634');

    expect($item)->not->toBeNull()
        ->and($item['difficulty'])->toBeGreaterThanOrEqual(2);
});

it('names no edition in both an appearance and a result clue of a nation', function () {
    $checked = 0;
    $errors = [];

    foreach (liveStepsOfKind('nation') as $item) {
        $played = [];
        $beaten = [];
        foreach ($item['steps'] as $step) {
            if ($step['type'] === 'appearance' && preg_match('/^Played at the (.+)$/', $step['text'], $match) === 1) {
                $played[] = $match[1];
            }
            if ($step['type'] === 'result' && preg_match('/^Beat .+ [0-9]+-[0-9]+ at the (.+)$/', $step['text'], $match) === 1) {
                $beaten[] = $match[1];
            }
        }
        $checked += $played !== [] && $beaten !== [] ? 1 : 0;
        if (array_intersect($played, $beaten) !== []) {
            $errors[] = "{$item['key']}: ".implode(', ', array_intersect($played, $beaten));
        }
    }

    expect($checked)->toBeGreaterThan(0)
        ->and($errors)->toBe([]);
});

it('gives no UEFA nation both its confederation and an appearance at the European Championship', function () {
    $withAppearance = 0;
    $uefa = 0;
    $errors = [];

    foreach (liveStepsOfKind('nation') as $item) {
        $steps = $item['steps'];
        $appearance = array_any($steps, fn (array $step): bool => $step['type'] === 'appearance');
        $member = array_any($steps, fn (array $step): bool => $step['type'] === 'confederation' && $step['text'] === 'A member of UEFA');
        $euro = array_any($steps, fn (array $step): bool => $step['type'] === 'appearance' && str_contains($step['text'], 'UEFA European Championship'));
        $withAppearance += $appearance ? 1 : 0;
        $uefa += $member ? 1 : 0;
        if ($member && $euro) {
            $errors[] = $item['key'];
        }
    }

    expect($withAppearance)->toBeGreaterThan(0)
        ->and($uefa)->toBeGreaterThan(0)
        ->and($errors)->toBe([]);
});

it('names no team in both an entrant and a result clue of one season of a competition', function () {
    $checked = 0;
    $errors = [];

    foreach (liveStepsOfKind('competition') as $item) {
        $entrants = [];
        $results = [];
        foreach ($item['steps'] as $step) {
            if ($step['type'] === 'entrant' && preg_match('/^(.+) played in it in (.+)$/', $step['text'], $match) === 1) {
                $entrants[] = [$match[1], $match[2]];
            }
            if ($step['type'] === 'result' && preg_match('/^(.+) beat (.+) [0-9]+-[0-9]+ in it in (.+)$/', $step['text'], $match) === 1) {
                $results[] = [$match[1], $match[2], $match[3]];
            }
        }
        $checked += $entrants !== [] && $results !== [] ? 1 : 0;
        foreach ($entrants as [$team, $season]) {
            foreach ($results as [$winner, $loser, $resultSeason]) {
                if ($season === $resultSeason && in_array($team, [$winner, $loser], true)) {
                    $errors[] = "{$item['key']}: $team in $season";
                }
            }
        }
    }

    expect($checked)->toBeGreaterThan(0)
        ->and($errors)->toBe([]);
});

it('keeps the best known club clue of every player puzzle, also with a league goals clue', function () {
    $items = liveStepsOfKind('player');
    $withGoals = 0;
    $errors = [];

    foreach ($items as $item) {
        $steps = $item['steps'];
        $hasBest = array_any($steps, fn (array $step): bool => $step['type'] === 'club' && $step['rank'] === 11);
        $withGoals += array_any($steps, fn (array $step): bool => $step['type'] === 'league_goals') ? 1 : 0;
        if (! $hasBest) {
            $errors[] = $item['key'];
        }
    }

    expect($withGoals)->toBeGreaterThan(0)
        ->and($errors)->toBe([]);
});

it('holds the Premier League puzzle without a type above the cap', function () {
    $item = array_find(liveStepsGenerated(), fn (array $item): bool => $item['key'] === 'competition-q9448');
    $counts = $item === null ? [] : array_count_values(array_column($item['steps'], 'type'));

    expect($item)->not->toBeNull()
        ->and(max($counts))->toBeLessThanOrEqual(config('content.step_by_step.max_per_type'))
        ->and(count($counts))->toBeGreaterThan(3);
});

it('holds the Mexico puzzle with 7 different clue types, none above the cap', function () {
    $item = array_find(liveStepsGenerated(), fn (array $item): bool => $item['key'] === 'nation-q96');
    $counts = $item === null ? [] : array_count_values(array_column($item['steps'], 'type'));

    expect($item)->not->toBeNull()
        ->and(max($counts))->toBeLessThanOrEqual(config('content.step_by_step.max_per_type'))
        ->and(count($counts))->toBe(7);
});

it('holds the Thierry Henry puzzle, as he passes the pool rule, and does not open it with his Red Bull New York spell', function () {
    $item = array_find(liveStepsGenerated(), fn (array $item): bool => $item['key'] === 'player-q45901');
    $people = liveStepsRows('people', ['Q45901']);
    $nationalTeams = array_fill_keys(array_column(liveStepsLines('national_teams.jsonl'), 'qid'), true);

    expect(liveStepsPasses($people['Q45901'], $nationalTeams))->toBeTrue()
        ->and($item)->not->toBeNull()
        ->and($item['steps'][0]['text'])->not->toBe('Played for Red Bull New York from 2010 to 2014');
});

// Before the pool rule (staging, 2026-12-06): easy 26, medium 153, hard 834 of 1 013 player puzzles. Easy rises above 26,
// and easy plus medium above 179 (owner decision on #119).
it('holds more easy and more easy plus medium player puzzles than before the pool rule', function () {
    $levels = array_count_values(array_column(liveStepsOfKind('player'), 'difficulty'));
    $easy = $levels[1] ?? 0;

    expect($easy)->toBeGreaterThan(26)
        ->and($easy + ($levels[2] ?? 0))->toBeGreaterThan(179);
});

it('has at least 100 hand-written puzzles')->todo();
