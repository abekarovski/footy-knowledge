<?php

use App\Catalogue\Fetch\SnapshotWriter;
use App\Content\Drafting\Datasets;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/GithubFetchSupport.php';

/*
 * catalogue:fetch --source=martj42 against the recorded martj42 files (tests/Fixtures/catalogue/martj42: whole rows of
 * the 2022, 1954 and 1938 World Cups, six friendlies, the CONIFA rows and the whole former_names.csv, every row on its
 * real line number) and the committed-format Wikidata snapshot in tests/Fixtures/catalogue/github-fetch.
 */

const M42 = 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:';

beforeEach(function () {
    githubFetchSetUp();
    fakeGithub();
    useMartj42List();
    useOpenfootballList(openfootballList());
});

afterEach(fn () => githubFetchTearDown());

it('fetches the four files at their pinned commit with the dataset User-Agent and keeps the raw copies in the run directory', function () {
    [$status, $output] = runGithubFetch('martj42');

    expect($status)->toBe(0, $output)
        ->and(test()->unrecorded->getArrayCopy())->toBe([])
        ->and(rawFilesOf('martj42'))->toBe(['international_results/former_names.csv', 'international_results/goalscorers.csv', 'international_results/results.csv', 'international_results/shootouts.csv']);

    $requests = collect(Http::recorded())->map(fn (array $pair) => $pair[0]);
    expect($requests)->toHaveCount(4);
    foreach ($requests as $request) {
        expect($request->url())->toStartWith('https://raw.githubusercontent.com/martj42/international_results/'.Datasets::SHAS[Datasets::MARTJ42].'/')
            ->and($request->header('User-Agent'))->toBe(['FootyKnowledge/1.0']);
    }
    foreach (array_keys(snapshotContents()) as $file) {
        expect($file)->toEndWith('.jsonl');
    }
});

it('writes matches, goals, shootouts and team names with every key in the contract order, sorted', function () {
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    foreach (['matches', 'goals', 'shootouts', 'team_names'] as $file) {
        $rows = snapshotRows("martj42/{$file}");
        expect($rows)->not->toBe([]);
        foreach ($rows as $row) {
            expect(array_keys($row))->toBe(SnapshotWriter::KEYS["martj42/{$file}"])
                ->and($row['retrieved'])->toBe('2026-12-02');
        }
        expect(File::get(test()->out."/martj42/{$file}.jsonl"))->toBe(SnapshotWriter::encode("martj42/{$file}", $rows));
    }
});

it('writes the 64 matches of the 2022 World Cup with their city, country and neutral flag, and the 172 goals', function () {
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    $matches = collect(snapshotRows('martj42/matches'));
    $wc = $matches->filter(fn (array $m) => $m['tournament'] === 'FIFA World Cup' && str_starts_with($m['date'], '2022'));
    $qatar = $wc->firstWhere('date', '2022-11-20');

    expect($wc)->toHaveCount(64)
        ->and($qatar)->toBe([
            'date' => '2022-11-20', 'home' => 'Q232731', 'away' => 'Q987584', 'score' => [0, 2], 'tournament' => 'FIFA World Cup',
            'city' => 'Al Khor', 'country' => 'Qatar', 'neutral' => false, 'ref' => M42.'results.csv#L45728', 'retrieved' => '2026-12-02',
        ]);

    $goals = collect(snapshotRows('martj42/goals'))->whereIn('match', $wc->pluck('ref'));
    expect($goals)->toHaveCount(172);
    foreach ($goals as $goal) {
        expect($goal['team'])->toMatch('/^Q\d+$/')
            ->and($goal['ref'])->toStartWith(M42.'goalscorers.csv#L');
    }
});

it('writes a friendly without goals and counts the matches that have a score and no scorer rows', function () {
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    $friendlies = collect(snapshotRows('martj42/matches'))->where('tournament', 'Friendly')->values();
    $goals = collect(snapshotRows('martj42/goals'));

    expect($friendlies->map(fn (array $m) => [$m['home'], $m['away'], $m['score']])->all())->toBe([
        ['Q83459', 'Q172014', [3, 0]],
        ['Q208635', 'Q232731', [2, 0]],
    ])
        ->and($goals->whereIn('match', $friendlies->pluck('ref')))->toBeEmpty()
        ->and($output)->toContain('2 matches without scorer data');
});

it('leaves a CONIFA match out, lists it as an unresolved team and counts it', function () {
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    $ref = M42.'results.csv#L37780';
    $review = collect(snapshotRows('review'))->where('source', 'martj42');
    $line = $review->firstWhere('ref', $ref);

    expect($line)->toBe([
        'source' => 'martj42', 'ref' => $ref, 'kind' => 'match', 'name' => 'Iraqi Kurdistan v Arameans Suryoye', 'team' => null,
        'date' => '2014-06-01', 'reason' => 'unresolved_team', 'candidates' => [],
    ])
        ->and(collect(snapshotRows('martj42/matches'))->pluck('ref'))->not->toContain($ref)
        ->and($output)->toMatch('/\d+ matches? not written: .*unresolved team/');

    // Both sides are named on a line of their own, each with the ref an override takes.
    expect($review->firstWhere('ref', $ref.'#home'))->toBe([
        'source' => 'martj42', 'ref' => $ref.'#home', 'kind' => 'national_team', 'name' => 'Iraqi Kurdistan', 'team' => null,
        'date' => '2014-06-01', 'reason' => 'unresolved', 'candidates' => [],
    ])
        ->and($review->firstWhere('ref', $ref.'#away'))->toMatchArray(['kind' => 'national_team', 'name' => 'Arameans Suryoye', 'reason' => 'unresolved']);
});

it('writes former names as team names on the team the current name resolves to, with their range and the line of the row', function () {
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    $rows = collect(snapshotRows('martj42/team_names'));
    $lines = explode("\n", File::get(GITHUB_FETCH_FIXTURES.'/martj42/former_names.csv'));
    $line = fn (string $needle) => collect($lines)->search(fn (string $l) => str_contains($l, $needle)) + 1;

    expect($rows->firstWhere('name', 'Gold Coast'))->toBe([
        'team' => 'Q172014', 'name' => 'Gold Coast', 'from' => '1950-05-28', 'to' => '1957-03-06',
        'ref' => M42.'former_names.csv#L'.$line('Gold Coast'), 'retrieved' => '2026-12-02',
    ])
        ->and($rows->firstWhere('name', 'FR Yugoslavia')['team'])->toBe('Q182740')
        ->and($rows->firstWhere('name', 'Serbia and Montenegro')['team'])->toBe('Q182740');

    // A former name whose current team is not in the snapshot is no row, and is listed.
    $review = collect(snapshotRows('review'))->where('source', 'martj42')->firstWhere('name', 'Benin');
    expect($rows->firstWhere('name', 'Dahomey'))->toBeNull()
        ->and($review)->toMatchArray(['kind' => 'national_team', 'reason' => 'unresolved', 'ref' => M42.'former_names.csv#L'.$line('Dahomey')]);
});

it('resolves a former name on the dates of its range and no other date', function () {
    $extra = "1955-06-01,Gold Coast,Brazil,1,0,Friendly,Accra,Ghana,FALSE\n1960-06-01,Gold Coast,Brazil,1,0,Friendly,Accra,Ghana,FALSE\n";
    fakeGithub(['martj42/international_results/results.csv' => fn (string $text) => mb_rtrim($text, "\n")."\n".$extra]);
    $lines = count(explode("\n", mb_rtrim(File::get(GITHUB_FETCH_FIXTURES.'/martj42/results.csv'), "\n")));

    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    $in = collect(snapshotRows('martj42/matches'))->firstWhere('ref', M42.'results.csv#L'.($lines + 1));
    $out = collect(snapshotRows('review'))->firstWhere('ref', M42.'results.csv#L'.($lines + 2));

    expect($in)->toMatchArray(['home' => 'Q172014', 'away' => 'Q83459', 'date' => '1955-06-01'])
        ->and($out)->toMatchArray(['reason' => 'unresolved_team', 'name' => 'Gold Coast v Brazil']);
});

it('writes the five shootouts of the 2022 World Cup with the winner and the first shooter, and none for a match left out', function () {
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    $matches = collect(snapshotRows('martj42/matches'))->keyBy('ref');
    $rows = collect(snapshotRows('martj42/shootouts'));
    $final = $rows->first(fn (array $row) => $matches[$row['match']]['date'] === '2022-12-18');

    expect($rows)->toHaveCount(5)
        ->and($final)->toMatchArray(['winner' => 'Q79800', 'first_shooter' => 'Q47774'])
        ->and($final['ref'])->toStartWith(M42.'shootouts.csv#L')
        ->and($matches[$final['match']]['home'])->toBe('Q79800');
});

it('runs the World Cup 2022 check when the openfootball files are committed, and passes', function () {
    useOpenfootballList(openfootballList());
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('World Cup 2022 check skipped');

    [$status, $output] = runGithubFetch('martj42');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('World Cup 2022 goals: ok')
        ->and($output)->toContain('openfootball: 172 goals (expected 172)')
        ->and($output)->toContain('martj42: 172 goals (expected 172)')
        ->and($output)->toMatch('/confirmed: \d+, single: \d+, conflicting: \d+, unresolved: \d+/');
});

it('runs the check from the openfootball fetch when the martj42 files are committed first', function () {
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('World Cup 2022 check skipped');

    [$status, $output] = runGithubFetch('openfootball');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('World Cup 2022 goals: ok');
});

it('fails the World Cup 2022 check when one goal is removed from martj42, exits non-zero and writes no file', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);
    $before = snapshotContents();

    $removeOne = function (string $text): string {
        $lines = explode("\n", $text);
        foreach ($lines as $i => $line) {
            if (str_starts_with($line, '2022-12-18,Argentina,France,')) {
                $lines[$i] = '';

                break;
            }
        }

        return implode("\n", $lines);
    };
    fakeGithub(['martj42/international_results/goalscorers.csv' => $removeOne]);

    [$status, $output] = runGithubFetch('martj42');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('World Cup 2022 goals: FAILED')
        ->and($output)->toContain('martj42: 171 goals (expected 172)')
        ->and($output)->toContain('Nothing written')
        ->and(snapshotContents())->toBe($before)
        ->and(File::isDirectory(test()->out.'/martj42'))->toBeFalse();
});

it('fails the World Cup 2022 check when one goal is removed from openfootball', function () {
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);
    $before = snapshotContents();

    $removeOne = function (string $text): string {
        $data = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        array_pop($data['matches'][63]['goals1']);

        return json_encode($data, JSON_THROW_ON_ERROR);
    };
    fakeGithub(['openfootball/worldcup.json/2022/worldcup-full.json' => $removeOne]);

    [$status, $output] = runGithubFetch('openfootball');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('World Cup 2022 goals: FAILED')
        ->and($output)->toContain('openfootball: 171 goals (expected 172)')
        ->and(snapshotContents())->toBe($before);
});

it('passes the check with goals whose scorer is unresolved in one source, because they are on the review list', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    $review = collect(snapshotRows('review'))->pluck('ref')->flip();
    $unresolved = collect(snapshotRows('martj42/goals'))->whereNull('scorer');

    expect($unresolved)->not->toBeEmpty();
    foreach ($unresolved as $goal) {
        expect($review)->toHaveKey($goal['ref']);
    }
});

it('lists a goal the two sources give at different minutes once as conflicting under martj42, and the openfootball fetch leaves those lines as they are', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    // One goal both sources list for Messi at other minutes: one conflicting fact, one line, under the openfootball ref.
    $messi = ['openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/63/goals1/2'];
    $lines = collect(snapshotRows('review'))->where('kind', 'goal')->where('reason', 'conflicting');
    expect($lines->pluck('ref')->sort()->values()->all())->toBe(collect($messi)->sort()->values()->all())
        ->and($lines->pluck('source')->unique()->all())->toBe(['martj42'])
        ->and($lines->first()['candidates'])->toBe(['Q615']);

    $before = snapshotContents();
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output)
        ->and(snapshotContents())->toBe($before);
});

it('rewrites only the martj42 lines of review.jsonl and keeps the lines of openfootball', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);
    $openfootball = collect(snapshotRows('review'))->where('source', 'openfootball')->values()->all();
    File::append(test()->out.'/review.jsonl', json_encode(['source' => 'martj42', 'ref' => 'stale', 'kind' => 'match', 'name' => 'Stale', 'team' => null, 'date' => null, 'reason' => 'duplicate', 'candidates' => []])."\n");

    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    $review = collect(snapshotRows('review'));
    expect($review->where('source', 'openfootball')->values()->all())->toBe($openfootball)
        ->and($review->pluck('ref'))->not->toContain('stale')
        ->and($review->where('source', 'martj42'))->not->toBeEmpty();
});

it('lets an override for both sides of a match write it, and an override for a scorer win over the name', function () {
    $ref = M42.'results.csv#L37780';
    File::put(test()->out.'/identity-overrides.jsonl', implode("\n", [
        json_encode(['source' => 'martj42', 'ref' => $ref.'#home', 'qid' => 'Q83459', 'evidence' => 'https://example.org/a']),
        json_encode(['source' => 'martj42', 'ref' => $ref.'#away', 'qid' => 'Q172014', 'evidence' => 'https://example.org/b']),
    ])."\n");

    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    $written = collect(snapshotRows('martj42/matches'))->firstWhere('ref', $ref);
    expect($written)->toMatchArray(['home' => 'Q83459', 'away' => 'Q172014'])
        ->and(collect(snapshotRows('review'))->pluck('ref'))->not->toContain($ref);

    $first = collect(snapshotRows('martj42/goals'))->first();
    $scorer = collect(snapshotRows('people'))->first()['qid'];
    $override = ['source' => 'martj42', 'ref' => $first['ref'], 'qid' => $scorer, 'evidence' => 'https://example.org/d'];
    File::append(test()->out.'/identity-overrides.jsonl', json_encode($override)."\n");
    File::deleteDirectory(test()->out.'/martj42');

    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output)
        ->and(collect(snapshotRows('martj42/goals'))->firstWhere('ref', $first['ref'])['scorer'])->toBe($scorer);
});

it('keeps the committed retrieved dates so a second run changes no byte', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);
    $first = snapshotContents();

    $this->travelTo(now()->addDays(3));
    foreach (['openfootball', 'martj42', 'openfootball', 'martj42'] as $source) {
        [$status, $output] = runGithubFetch($source);
        expect($status)->toBe(0, $output);
    }

    expect(snapshotContents())->toBe($first);
});

it('prints the files read, the resolution counts, the review lines, the checks and the row and byte table', function () {
    [$status, $output] = runGithubFetch('martj42');
    expect($status)->toBe(0, $output);

    expect($output)->toContain('international_results/results.csv')
        ->and($output)->toMatch('/national_team: \d+ resolved/')
        ->and($output)->toMatch('/person: \d+ resolved/')
        ->and($output)->toMatch('/\d+ review lines written/');

    foreach (['martj42/matches.jsonl', 'martj42/goals.jsonl', 'martj42/shootouts.jsonl', 'martj42/team_names.jsonl', 'review.jsonl'] as $file) {
        $path = test()->out.'/'.$file;
        expect($output)->toMatch('/'.preg_quote($file, '/').'\s+\|\s+'.mb_substr_count(File::get($path), "\n").'\s+\|\s+'.filesize($path).'/');
    }
});
