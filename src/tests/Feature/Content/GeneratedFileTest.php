<?php

use App\Catalogue\EntityWriter;
use App\Catalogue\JsonLines;
use App\Content\ContentPack;
use App\Content\Drafting\Datasets;
use App\Content\Generation\Associations\AssociationsGenerator;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\TeamGender;
use App\Game\Rounds\AssociationsRound;
use App\Models\Puzzle;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Illuminate\Support\Facades\File;

// The committed database/content/associations-generated.json, as content:generate-associations wrote it from the
// committed catalogue snapshot. The snapshot is not loaded: the test stores only the entities the file names.

/** @return list<array<string, mixed>> */
function generatedFileItems(): array
{
    static $items = null;

    return $items ??= json_decode(File::get(database_path('content/associations-generated.json')), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, true> every QID the file names: answers and tags */
function generatedFileQids(): array
{
    $qids = [];
    foreach (generatedFileItems() as $item) {
        foreach ([...array_column($item['columns'], 'answer'), ...$item['tags']] as $qid) {
            $qids[$qid] = true;
        }
    }

    return $qids;
}

/**
 * The committed snapshot's lines of the QIDs the file names, and of every competition.
 *
 * @return array<string, array{EntityKind, array<string, mixed>}> by QID
 */
function generatedFileSnapshot(): array
{
    static $found = null;
    if ($found !== null) {
        return $found;
    }

    $files = [
        'people' => EntityKind::Person, 'clubs' => EntityKind::Club, 'nations' => EntityKind::Nation, 'stadiums' => EntityKind::Stadium,
        'national_teams' => EntityKind::NationalTeam, 'competitions' => EntityKind::Competition, 'editions' => EntityKind::Edition,
    ];
    $wanted = generatedFileQids();
    $found = [];
    foreach ($files as $file => $kind) {
        foreach (JsonLines::read(database_path("catalogue/{$file}.jsonl")) as $row) {
            if (isset($wanted[$row['qid']]) || $kind === EntityKind::Competition) {
                $found[$row['qid']] = [$kind, $row];
            }
        }
    }

    return $found;
}

/** @param  array{text: string, accept: list<string>, keyword_groups: list<list<string>>}  $final  what AssociationsRound::guess() takes */
function generatedFileFinalTakes(array $final, string $text): bool
{
    $guess = TextNormalizer::norm($text);

    return (new AnswerMatcher)->hasKeys($guess, $final['keyword_groups'])
        || in_array($guess, array_map(TextNormalizer::norm(...), [$final['text'], ...$final['accept']]), true);
}

/** @return list<string> the keys of one link kind */
function generatedFileKeys(string $kind): array
{
    return array_values(array_filter(array_column(generatedFileItems(), 'key'), fn (string $key) => str_starts_with($key, "{$kind}-")));
}

it('holds at least 500 puzzles, at least one of every link kind, sorted by key', function () {
    $keys = array_column(generatedFileItems(), 'key');
    $sorted = $keys;
    sort($sorted, SORT_STRING);

    expect(count($keys))->toBeGreaterThanOrEqual(500)
        ->and($keys)->toBe($sorted)
        ->and(count(array_unique($keys)))->toBe(count($keys));
    $ofAKind = 0;
    foreach (AssociationsGenerator::KINDS as $kind) {
        expect(count(generatedFileKeys($kind)))->toBeGreaterThan(0, $kind);
        $ofAKind += count(generatedFileKeys($kind));
    }
    expect($ofAKind)->toBe(count($keys));
});

it('names only entities of the committed snapshot, answers of the four answer kinds', function () {
    $snapshot = generatedFileSnapshot();
    $answerKinds = [EntityKind::Person, EntityKind::Club, EntityKind::Stadium, EntityKind::NationalTeam];
    $unknown = array_keys(array_diff_key(generatedFileQids(), $snapshot));

    expect($unknown)->toBe([]);
    foreach (generatedFileItems() as $item) {
        foreach ($item['columns'] as $column) {
            expect($answerKinds)->toContain($snapshot[$column['answer']][0]);
        }
    }
});

it('cites a Wikidata item or statement or a pinned dataset file in every column', function () {
    $wikidata = '~^https://www\.wikidata\.org/wiki/Q[1-9]\d*(#[Qq][1-9]\d*\$[0-9A-Fa-f-]+)?$~';
    $github = '~^https://github\.com/([\w.-]+/[\w.-]+)/blob/([0-9a-f]{40})/[^#\s]+(#L[1-9]\d*)?$~';
    $other = [];
    foreach (generatedFileItems() as $item) {
        foreach ($item['columns'] as $column) {
            expect($column['sources'])->not->toBe([], $item['key']);
            foreach ($column['sources'] as $source) {
                $pinned = preg_match($github, $source['url'], $m) === 1 && (Datasets::SHAS[$m[1]] ?? null) === $m[2];
                if (! $pinned && preg_match($wikidata, $source['url']) !== 1) {
                    $other[] = $source['url'];
                }
            }
        }
    }

    expect($other)->toBe([]);
});

it('starts every puzzle with a clue no other puzzle starts with', function () {
    $first = [];
    foreach ([...json_decode(File::get(database_path('content/associations.json')), true), ...generatedFileItems()] as $item) {
        $first[] = TextNormalizer::norm($item['columns'][0]['clues'][0]);
    }

    expect(array_diff_assoc($first, array_unique($first)))->toBe([]);
});

it('takes the common short name of a well known club, as a column answer and as the final', function (string $qid, string $short) {
    $guess = TextNormalizer::norm($short);
    $matcher = new AnswerMatcher;
    $asColumn = $asFinal = 0;
    foreach (generatedFileItems() as $item) {
        foreach ($item['columns'] as $column) {
            if ($column['answer'] === $qid) {
                $accepted = array_map(TextNormalizer::norm(...), [generatedFileSnapshot()[$qid][1]['name'], $column['name'], ...$column['extra_aliases']]);
                expect($matcher->isName($guess, $accepted))->toBeTrue("the column {$column['name']} of {$item['key']}");
                $asColumn++;
            }
        }
        if (str_starts_with($item['key'], 'club-'.mb_strtolower($qid).'-')) {
            expect(generatedFileFinalTakes($item['final'], $short))->toBeTrue("the final of {$item['key']}");
            $asFinal++;
        }
    }

    expect($asFinal)->toBeGreaterThan(0)->and($asColumn + $asFinal)->toBeGreaterThan(0);
})->with([
    'Juventus' => ['Q1422', 'Juventus'], 'Real Madrid' => ['Q8682', 'Real Madrid'], 'Barcelona' => ['Q7156', 'Barcelona'],
    'Inter' => ['Q631', 'Inter'], 'Milan' => ['Q1543', 'Milan'], 'Roma' => ['Q2739', 'Roma'], 'Bayern' => ['Q15789', 'Bayern'],
    'Dortmund' => ['Q41420', 'Dortmund'], 'PSG' => ['Q483020', 'PSG'], 'Lazio' => ['Q2609', 'Lazio'],
    'Fiorentina' => ['Q2052', 'Fiorentina'], 'Ajax' => ['Q81888', 'Ajax'], 'Benfica' => ['Q131499', 'Benfica'],
    'Man Utd' => ['Q18656', 'Man Utd'], 'Man City' => ['Q50602', 'Man City'],
]);

it('takes the short name of a long named club or stadium as its column answer', function (string $qid, string $short) {
    $guess = TextNormalizer::norm($short);
    $columns = 0;
    foreach (generatedFileItems() as $item) {
        foreach ($item['columns'] as $column) {
            if ($column['answer'] === $qid) {
                $accepted = array_map(TextNormalizer::norm(...), [generatedFileSnapshot()[$qid][1]['name'], $column['name'], ...$column['extra_aliases']]);
                expect((new AnswerMatcher)->isName($guess, $accepted))->toBeTrue("the column {$column['name']} of {$item['key']}");
                $columns++;
            }
        }
    }

    expect($columns)->toBeGreaterThan(0);
})->with([
    'Colo-Colo' => ['Q207373', 'Colo-Colo'], 'Cercle Brugge' => ['Q364698', 'Cercle Brugge'], 'Riazor' => ['Q22130', 'Riazor'],
    'Hull' => ['Q19477', 'Hull'], 'Huddersfield' => ['Q19473', 'Huddersfield'],
]);

it('takes no other club for the final of a short named one', function (string $qid, string $wrong) {
    $finals = array_values(array_filter(generatedFileItems(), fn (array $item) => str_starts_with($item['key'], 'club-'.mb_strtolower($qid).'-')));

    expect($finals)->not->toBe([]);
    foreach ($finals as $item) {
        expect(generatedFileFinalTakes($item['final'], $wrong))->toBeFalse($item['key']);
    }
})->with([
    'Inter for Milan' => ['Q1543', 'Inter'], 'Milan for Inter' => ['Q631', 'Milan'], 'Lazio for Roma' => ['Q2739', 'Lazio'],
    'Inter Miami for Inter' => ['Q631', 'Inter Miami'], 'Dortmund for Bayern' => ['Q15789', 'Dortmund'],
]);

it('takes a nation by its name as the final', function () {
    $finals = array_values(array_filter(generatedFileItems(), fn (array $item) => preg_match('/^nation-(players|clubs|stadiums)-q21-/', $item['key']) === 1
        || preg_match('/^nation-(players|clubs|stadiums)-q155-/', $item['key']) === 1));

    expect($finals)->not->toBe([]);
    foreach ($finals as $item) {
        expect(generatedFileFinalTakes($item['final'], $item['final']['text']))->toBeTrue($item['key'])
            ->and(generatedFileFinalTakes($item['final'], 'Italy'))->toBeFalse($item['key']);
    }
});

it('passes the pack rules', function () {
    expect(ContentPack::load(database_path('content'))->errors())->toBe([]);
});

/** db:seed on a database that holds only the entities the file names. */
function generatedFileSeed(): void
{
    $writer = app(EntityWriter::class);
    $snapshot = generatedFileSnapshot();
    // Competitions first: an edition belongs to one.
    uasort($snapshot, fn (array $a, array $b) => ($b[0] === EntityKind::Competition) <=> ($a[0] === EntityKind::Competition));
    $competitions = [];
    foreach ($snapshot as $qid => [$kind, $row]) {
        $attributes = match ($kind) {
            EntityKind::Competition => ['type' => CompetitionType::from($row['type'])],
            EntityKind::NationalTeam => ['gender' => TeamGender::from($row['gender'])],
            EntityKind::Edition => ['competition_id' => $competitions[$row['competition']], 'season' => $row['season']],
            default => [],
        };
        $entity = $writer->syncCatalogue($kind, $qid, $row['name'] ?? "{$row['season']} {$row['competition']}", $attributes, false, $row['sitelinks']);
        if ($kind === EntityKind::Competition) {
            $competitions[$qid] = $entity->id;
        }
    }

    test()->artisan('db:seed', ['--force' => true])->assertSuccessful();
}

it('is published in full by db:seed, every link kind among it', function () {
    generatedFileSeed();

    $published = Puzzle::query()->where('game', Game::Associations)->where('source', PuzzleSource::Generated)
        ->where('status', PuzzleStatus::Published)->pluck('label')->all();
    expect(count($published))->toBe(count(generatedFileItems()))->toBeGreaterThanOrEqual(500);
    foreach (AssociationsGenerator::KINDS as $kind) {
        expect(array_filter($published, fn (string $label) => str_starts_with($label, "{$kind}-")))->not->toBe([], $kind);
    }
});

it('can solve every column and every final of the published puzzles with names of at most four words', function () {
    generatedFileSeed();
    $matcher = new AnswerMatcher;
    // What AssociationsRound::guess() matches a column against.
    $round = app(AssociationsRound::class);
    $accepted = fn (array $column): array => (fn () => $this->accepted($column['answer'], $column['extra_aliases']))->call($round);
    // A name the column matcher takes: it refuses a guess of more than four words.
    $short = fn (string $name): bool => $matcher->isName($name, [$name]);

    $problems = [];
    $puzzles = Puzzle::query()->where('game', Game::Associations)->where('status', PuzzleStatus::Published)->orderBy('label')->get();
    foreach ($puzzles as $puzzle) {
        foreach ($puzzle->solution['columns'] as $column) {
            $forms = $accepted($column);
            if (array_filter($forms, fn (string $form) => $matcher->isName($form, $forms)) === []) {
                $problems[] = "{$puzzle->label} column {$column['key']}: {$column['answer']['text']}";
            }
        }
        // The final is right with one short name of every key group.
        $typed = [];
        foreach ($puzzle->solution['final']['keyword_groups'] as $group) {
            $keys = array_values(array_filter(array_map(trim(...), $group), $short));
            $typed[] = $keys[0] ?? '';
        }
        if (in_array('', $typed, true) || ! generatedFileFinalTakes($puzzle->solution['final'], implode(' ', $typed))
            || ! generatedFileFinalTakes($puzzle->solution['final'], $puzzle->solution['final']['text'])) {
            $problems[] = "{$puzzle->label} final: {$puzzle->solution['final']['text']}";
        }
    }

    expect($puzzles->count())->toBeGreaterThan(count(generatedFileItems()))
        ->and($problems)->toBe([]);
});
