<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\FactIndex;
use Tests\Fixtures\CatalogueFixture;

// The snapshot is streamed: load() validates line by line and keeps no line, a file is read again from disk by
// stream(), chunks() and lines(). The rules and their messages are tested in CatalogueSnapshotTest (CatalogueSyncTest).

afterEach(function () {
    CatalogueFixture::cleanup();
});

/**
 * The valid fixture snapshot with $extra more people (QIDs from Q2000000 up, each with the spells of Zidane).
 */
function snapshotWithPeople(int $extra): string
{
    return CatalogueFixture::make(['people' => function (array $lines) use ($extra): array {
        $template = array_values(array_filter($lines, fn (array $line) => $line['qid'] === 'Q1835'))[0];
        for ($i = 0; $i < $extra; $i++) {
            $lines[] = [...$template, 'qid' => 'Q'.(100000000 + $i), 'name' => "Generated Player $i"];
        }

        return $lines;
    }]);
}

it('keeps no line after load(): a file of several MB leaves a few KB in memory', function () {
    $dir = snapshotWithPeople(22000);
    $size = filesize("$dir/people.jsonl");
    gc_collect_cycles();
    $before = memory_get_usage();

    $snapshot = CatalogueSnapshot::load($dir);
    gc_collect_cycles();
    $kept = memory_get_usage() - $before;

    // Held whole as arrays, these lines are several times their size on disk.
    expect($snapshot->errors())->toBe([])
        ->and($size)->toBeGreaterThan(8_000_000)
        ->and($kept)->toBeLessThan(1_000_000);
});

it('reads a file again from disk as a generator, one line at a time', function () {
    $snapshot = CatalogueSnapshot::load(CatalogueFixture::make());

    $stream = $snapshot->stream('people');
    expect($stream)->toBeInstanceOf(Generator::class)
        ->and(iterator_to_array($stream, false))->toBe(CatalogueFixture::lines('people'))
        ->and($snapshot->lines('people'))->toBe(CatalogueFixture::lines('people'))
        ->and($snapshot->lines('martj42/matches'))->toBe(CatalogueFixture::lines('martj42/matches'));
});

it('cuts a file into chunks, the last one shorter, none for a file that is not there', function () {
    $snapshot = CatalogueSnapshot::load(CatalogueFixture::make(['martj42/shootouts' => null]));
    $people = CatalogueFixture::lines('people');

    $chunks = iterator_to_array($snapshot->chunks('people', 10), false);

    expect($chunks)->toHaveCount((int) ceil(count($people) / 10))
        ->and(array_merge(...$chunks))->toBe($people)
        ->and(iterator_to_array($snapshot->chunks('martj42/shootouts'), false))->toBe([])
        ->and($snapshot->has('martj42/shootouts'))->toBeFalse();
});

it('streams only the lines that have the right keys and, for an entity file, a valid QID', function () {
    $dir = CatalogueFixture::make(['people' => fn (array $lines) => [
        ...$lines,
        ['qid' => 'Q2000000', 'name' => 'Missing keys'],
        [...$lines[0], 'qid' => 'not a qid'],
    ]], ['martj42/shootouts.jsonl' => "not json\n"]);
    $snapshot = CatalogueSnapshot::load($dir);

    expect($snapshot->errors())->not->toBe([])
        ->and($snapshot->lines('people'))->toBe(CatalogueFixture::lines('people'))
        ->and($snapshot->lines('martj42/shootouts'))->toBe([]);
    // checkDatabase() walks the same filtered stream: lines that are not entities never reach the database query.
    $snapshot->checkDatabase();
});

it('reports the errors of several files in one run, with their lines, and a missing last newline', function () {
    $dir = CatalogueFixture::make(
        [
            'people' => fn (array $lines) => array_map(fn (array $l) => $l['qid'] === 'Q615' ? [...$l, 'born' => '1987-02-30'] : $l, $lines),
            'clubs' => fn (array $lines) => array_map(fn (array $l) => $l['qid'] === 'Q7156' ? [...$l, 'founded_year' => 'x'] : $l, $lines),
        ],
        ['martj42/matches.jsonl' => mb_rtrim((string) file_get_contents(CatalogueFixture::DIR.'/valid/martj42/matches.jsonl'), "\n")."\n\n"],
    );
    $errors = CatalogueSnapshot::load($dir)->errors();

    expect($errors)->toContain('people.jsonl line 1 (Q615): born must be a YYYY-MM-DD, YYYY-MM or YYYY date or null, got "1987-02-30"')
        ->and(implode("\n", $errors))->toContain('clubs.jsonl line')
        ->and(implode("\n", $errors))->toContain('(Q7156): founded_year must be a whole number')
        ->and($errors)->toContain('martj42/matches.jsonl line 5: empty line');
});

it('indexes the match files by year: the rows of a year are the lines dated in it, goals follow their match', function () {
    $snapshot = CatalogueSnapshot::load(CatalogueFixture::make());
    $index = FactIndex::build($snapshot);

    $years = [];
    foreach (['openfootball/matches', 'martj42/matches'] as $file) {
        foreach ($snapshot->lines($file) as $match) {
            $years[(int) mb_substr($match['date'], 0, 4)] = true;
        }
    }
    ksort($years);
    expect($index->years())->toBe(array_keys($years));

    foreach (['openfootball', 'martj42'] as $source) {
        $matches = $snapshot->lines("$source/matches");
        $yearOf = [];
        foreach ($matches as $match) {
            $yearOf[$match['ref']] = (int) mb_substr($match['date'], 0, 4);
        }
        $goals = 0;
        foreach ($index->years() as $year) {
            $rows = $index->rows("$source/matches", $year);
            expect($rows)->toBe(array_values(array_filter($matches, fn (array $m) => (int) mb_substr($m['date'], 0, 4) === $year)));
            foreach ($index->rows("$source/goals", $year) as $goal) {
                expect($yearOf[$goal['match']])->toBe($year);
                $goals++;
            }
        }
        expect($goals)->toBe(count($snapshot->lines("$source/goals")));
    }

    $shootouts = array_merge(...array_map(fn (int $year) => $index->shootouts($year), $index->years()));
    expect($shootouts)->toHaveCount(count($snapshot->lines('martj42/shootouts')));
});
