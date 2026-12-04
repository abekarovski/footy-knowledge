<?php

use App\Catalogue\Fetch\SnapshotWriter;
use App\Content\Drafting\Datasets;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/GithubFetchSupport.php';

/*
 * catalogue:fetch --source=openfootball against the recorded openfootball files (tests/Fixtures/catalogue/openfootball)
 * and the committed-format Wikidata snapshot in tests/Fixtures/catalogue/github-fetch (README.md there). The file list
 * is narrowed to the fixtures through the fetcher's second constructor argument; no test reaches GitHub.
 */

const WC22_JSON = 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json';

beforeEach(function () {
    githubFetchSetUp();
    fakeGithub();
    useOpenfootballList(openfootballList());
});

afterEach(fn () => githubFetchTearDown());

/** An edit for en.1.json: the first match of $team gets the opposite result, so its points change. */
function flipFirstResult(string $team): Closure
{
    return function (string $text) use ($team): string {
        $data = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        foreach ($data['matches'] as $i => $match) {
            if ($match['team1'] !== $team && $match['team2'] !== $team) {
                continue;
            }
            $home = $match['team1'] === $team;
            [$mine, $theirs] = $home ? $match['score']['ft'] : array_reverse($match['score']['ft']);
            [$mine, $theirs] = $mine > $theirs ? [0, 5] : [5, 0];
            $data['matches'][$i]['score']['ft'] = $home ? [$mine, $theirs] : [$theirs, $mine];

            break;
        }

        return json_encode($data, JSON_THROW_ON_ERROR);
    };
}

it('fetches every listed file at its pinned commit with the dataset User-Agent, and skips an in-progress season without a request', function () {
    $list = openfootballList([...OPENFOOTBALL_FIXTURE_FILES, 'openfootball/football.json' => ['2015-16/en.1.json', '2026-27/en.1.json']]);
    useOpenfootballList($list);

    [$status, $output] = runGithubFetch('openfootball');

    expect($status)->toBe(0, $output)
        ->and(test()->unrecorded->getArrayCopy())->toBe([]);

    $requests = collect(Http::recorded())->map(fn (array $pair) => $pair[0]);
    expect($requests)->toHaveCount(7);
    foreach ($requests as $request) {
        expect($request->url())->toMatch('~^https://raw\.githubusercontent\.com/openfootball/[a-z.-]+/[0-9a-f]{40}/~')
            ->and($request->header('User-Agent'))->toBe(['FootyKnowledge/1.0']);
        preg_match('~githubusercontent\.com/([^/]+/[^/]+)/([0-9a-f]{40})/~', $request->url(), $m);
        expect($m[2])->toBe(Datasets::SHAS[$m[1]]);
    }
    expect(collect($requests)->map->url()->implode(' '))->not->toContain('2026-27')
        ->and($output)->toContain('2026-27/en.1.json')
        ->and($output)->toContain('1 in-progress file skipped');
});

it('keeps the raw copies in the run directory and writes only snapshot files into the catalogue directory', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    expect(rawFilesOf('openfootball'))->toBe([
        'england/2009-10/1-premierleague.txt',
        'euro/1984--france/euro.txt',
        'football.json/2015-16/en.1.json',
        'football.json/2015-16/uefa.cl.json',
        'worldcup.json/1954/worldcup-full.json',
        'worldcup.json/2022/worldcup-full.json',
        'worldcup/more/1954_squads.txt',
        'worldcup/more/2022_squads.txt',
    ]);
    expect(File::exists(test()->runs.'/20261202-100000/openfootball/football.json/2015-16/en.1.json'))->toBeTrue();

    foreach (array_keys(snapshotContents()) as $file) {
        expect($file)->toEndWith('.jsonl');
    }
    expect(array_keys(snapshotContents()))->toContain('openfootball/matches.jsonl', 'openfootball/goals.jsonl', 'openfootball/squads.jsonl', 'review.jsonl');
});

it('writes matches, goals and squads with every key in the contract order, sorted, with retrieved today', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    foreach (['matches', 'goals', 'squads'] as $file) {
        $rows = snapshotRows("openfootball/{$file}");
        expect($rows)->not->toBe([]);
        foreach ($rows as $row) {
            expect(array_keys($row))->toBe(SnapshotWriter::KEYS["openfootball/{$file}"])
                ->and($row['retrieved'])->toBe('2026-12-02');
        }
        expect(File::get(test()->out."/openfootball/{$file}.jsonl"))->toBe(SnapshotWriter::encode("openfootball/{$file}", $rows));
    }

    foreach (snapshotRows('openfootball/matches') as $match) {
        expect($match['home'])->toMatch('/^Q[1-9]\d*$/')->and($match['away'])->toMatch('/^Q[1-9]\d*$/')
            ->and($match['date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
            ->and($match['ref'])->toMatch('~^openfootball/[a-z.-]+@[0-9a-f]{40}:.+#(L\d+|/.+)$~');
    }
});

it('passes the 2015-16 Premier League check on the recorded file and prints the four values', function () {
    [$status, $output] = runGithubFetch('openfootball');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('2015-16 Premier League table: ok')
        ->and($output)->toContain('Leicester City: 81 (expected 81)')
        ->and($output)->toContain('Arsenal FC: 71 (expected 71)')
        ->and($output)->toContain('Tottenham Hotspur: 70 (expected 70)')
        ->and($output)->toContain('Aston Villa: 17 (expected 17)');
});

it('fails the 2015-16 check on one altered recorded result, exits non-zero and writes no file', function () {
    fakeGithub(['openfootball/football.json/2015-16/en.1.json' => flipFirstResult('Leicester City')]);
    $before = snapshotContents();

    [$status, $output] = runGithubFetch('openfootball');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('2015-16 Premier League table: FAILED')
        ->and($output)->toContain('Nothing written')
        ->and(snapshotContents())->toBe($before)
        ->and(File::isDirectory(test()->out.'/openfootball'))->toBeFalse();
});

it('moves a match dated a year too early one year on, writes the new date and lists the file with its count in the report', function () {
    // The last match of the file read as May 2015, a source error as in the 2019-20 file (2019-07 for 2020-07).
    fakeGithub(['openfootball/football.json/2015-16/en.1.json' => function (string $text): string {
        $data = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        $last = array_key_last($data['matches']);
        $data['matches'][$last]['date'] = '2015-05-15';

        return json_encode($data, JSON_THROW_ON_ERROR);
    }]);

    [$status, $output] = runGithubFetch('openfootball');

    $dates = array_column(array_filter(snapshotRows('openfootball/matches'), fn (array $m) => str_ends_with($m['ref'], '2015-16/en.1.json#/matches/379')), 'date');
    expect($status)->toBe(0, $output)
        ->and(array_values($dates))->toBe(['2016-05-15'])
        ->and($output)->toContain('football.json/2015-16/en.1.json: 1 date moved one year on (source error): 2015-05-15 became 2016-05-15');
});

it('resolves the clubs of the edition and, outside its list, the clubs of its nation', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $league = array_values(array_filter(snapshotRows('openfootball/matches'), fn (array $m) => $m['competition'] === 'premier_league' && $m['season'] === '2015-16'));
    $four = [Q_ARSENAL, Q_ASTON_VILLA, Q_TOTTENHAM, Q_LEICESTER];
    $among = array_values(array_filter($league, fn (array $m) => in_array($m['home'], $four, true) && in_array($m['away'], $four, true)));

    // The four clubs of the fixture edition (Arsenal Q9617, Aston Villa Q18711, Tottenham Q18741, Leicester Q19481) play each other twice.
    expect($among)->toHaveCount(12)
        ->and(array_count_values(array_column($among, 'home')))->toEqualCanonicalizing([Q_ARSENAL => 3, Q_ASTON_VILLA => 3, Q_TOTTENHAM => 3, Q_LEICESTER => 3])
        ->and(array_count_values(array_column($among, 'away')))->toEqualCanonicalizing([Q_ARSENAL => 3, Q_ASTON_VILLA => 3, Q_TOTTENHAM => 3, Q_LEICESTER => 3]);

    // Chelsea (Q9616) is no P1923 team of the fixture edition but a club of England in clubs.jsonl.
    expect(collect($league)->contains(fn (array $m) => $m['home'] === 'Q9616' || $m['away'] === 'Q9616'))->toBeTrue();
});

it('resolves Arsenal FC and Arsenal to the same club', function () {
    $arsenal = function (): array {
        [$status, $output] = runGithubFetch('openfootball');
        expect($status)->toBe(0, $output);
        File::delete(test()->out.'/review.jsonl');

        return collect(snapshotRows('openfootball/matches'))
            ->filter(fn (array $m) => str_contains($m['ref'], 'england@') && ($m['home'] === Q_ARSENAL || $m['away'] === Q_ARSENAL))
            ->pluck('ref')->all();
    };

    $withSuffix = $arsenal();
    File::deleteDirectory(test()->out.'/openfootball');
    fakeGithub(['openfootball/england/2009-10/1-premierleague.txt' => replaceText('Arsenal FC', 'Arsenal')]);
    $without = $arsenal();

    expect($withSuffix)->not->toBe([])
        ->and($without)->toBe($withSuffix);
});

const Q_ARSENAL = 'Q9617';
const Q_ASTON_VILLA = 'Q18711';
const Q_TOTTENHAM = 'Q18741';
const Q_LEICESTER = 'Q19481';

it('puts the matches of a club the snapshot does not hold on the review list as an unresolved team and writes none of them', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $review = collect(snapshotRows('review'))->where('source', 'openfootball');
    $swansea = $review->where('kind', 'match')->where('reason', 'unresolved_team')->filter(fn (array $row) => str_contains($row['name'], 'Swansea City') && str_contains($row['ref'], 'en.1.json'));

    expect($swansea)->toHaveCount(38)
        ->and($swansea->first())->toMatchArray(['kind' => 'match', 'team' => null, 'reason' => 'unresolved_team', 'candidates' => []])
        ->and($swansea->first()['ref'])->toContain('football.json@')
        ->and($swansea->first()['date'])->toMatch('/^2015-|^2016-/');
    expect(collect(snapshotRows('openfootball/matches'))->pluck('ref')->intersect($swansea->pluck('ref')))->toBeEmpty();

    // The side that did not resolve has a line of its own, so a reviewer sees which name failed and can override it
    // by `<match ref>#home` or `#away`.
    $sides = $review->where('kind', 'club')->where('reason', 'unresolved')->filter(fn (array $row) => $row['name'] === 'Swansea City' && str_contains($row['ref'], 'en.1.json'));
    expect($sides)->toHaveCount(38)
        ->and($sides->first())->toMatchArray(['kind' => 'club', 'name' => 'Swansea City', 'team' => null, 'reason' => 'unresolved', 'candidates' => []])
        ->and($sides->first()['ref'])->toMatch('/#(home|away)$/')
        ->and($swansea->pluck('ref')->all())->toContain(preg_replace('/#(home|away)$/', '', $sides->first()['ref']))
        ->and($sides->first()['date'])->toMatch('/^2015-|^2016-/');
});

it('resolves the 1954 World Cup\'s West Germany to the German national team through its dated name', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $matches = array_values(array_filter(snapshotRows('openfootball/matches'), fn (array $m) => $m['competition'] === 'world_cup' && $m['season'] === '1954'));
    $hungary = 'Q170561';
    $germany = 'Q43310';

    $matches = array_values(array_filter($matches, fn (array $m) => $m['home'] === $germany || $m['away'] === $germany));

    expect($matches)->toHaveCount(2)
        ->and(collect($matches)->map(fn (array $m) => [$m['home'], $m['away'], $m['score']])->all())->toBe([
            [$hungary, $germany, [8, 3]],
            [$germany, $hungary, [3, 2]],
        ]);

    $review = collect(snapshotRows('review'))->where('source', 'openfootball')->where('reason', 'unresolved_team');
    expect($review->pluck('name')->all())->toContain('West Germany v Turkey', 'West Germany v Yugoslavia', 'West Germany v Austria');
});

it('writes the 172 goals of the 2022 World Cup with minutes, stoppage and scorers, and an own goal on the benefiting team', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $goals = array_values(array_filter(snapshotRows('openfootball/goals'), fn (array $g) => str_starts_with($g['match'], WC22_JSON)));
    $byRef = array_column($goals, null, 'ref');

    expect($goals)->toHaveCount(172)
        ->and(collect($goals)->whereNotNull('stoppage'))->not->toBeEmpty()
        ->and(collect($goals)->where('penalty', true))->not->toBeEmpty();

    $raw = json_decode(File::get(GITHUB_FETCH_FIXTURES.'/openfootball/worldcup.json/2022/worldcup-full.json'), true);
    $own = [];
    foreach ($raw['matches'] as $i => $match) {
        foreach (['goals1', 'goals2'] as $key) {
            foreach ($match[$key] ?? [] as $g => $goal) {
                if (($goal['owngoal'] ?? false) === true) {
                    $own[] = [WC22_JSON."#/matches/{$i}/{$key}/{$g}", $key === 'goals1' ? $match['team1'] : $match['team2']];
                }
            }
        }
    }
    expect($own)->not->toBe([]);
    foreach ($own as [$ref]) {
        expect($byRef[$ref]['own_goal'])->toBeTrue();
    }

    // Niclas FUELLKRUG's goal for Germany against Spain (goals2 of the match with team2 Germany).
    $fuellkrug = collect($goals)->where('scorer_name', 'Niclas FUELLKRUG')->all();
    expect($fuellkrug)->not->toBe([])
        ->and(collect($fuellkrug)->pluck('scorer')->unique()->all())->toBe(['Q326159'])
        ->and(collect($fuellkrug)->pluck('team')->unique()->all())->toBe(['Q43310']);
});

it('resolves a squad line to its candidate with the birth date, FUELLKRUG to Füllkrug among them', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $squad = collect(snapshotRows('openfootball/squads'))->where('competition', 'world_cup')->where('season', '2022');
    $byName = fn (string $name) => $squad->firstWhere('name', $name);

    expect($byName('Niclas FUELLKRUG'))->toBe([
        'competition' => 'world_cup', 'season' => '2022', 'team' => 'Q43310', 'person' => 'Q326159', 'name' => 'Niclas FUELLKRUG',
        'shirt' => 9, 'born' => '1993-02-09',
        'ref' => 'openfootball/worldcup@25260b1d629c74ade80b5724b0b7e21cd1104458:more/2022_squads.txt#L625', 'retrieved' => '2026-12-02',
    ])
        ->and($byName('Ilkay GUENDOGAN')['person'])->toBe('Q161089')
        ->and($byName('CHO Guesung')['person'])->toBe('Q69696822')
        ->and($byName('SALEH ALSHEHRI')['person'])->toBe('Q7403894')
        ->and($byName('Lionel MESSI')['person'])->toBe('Q615');
});

it('adds a resolved candidate to people.jsonl and names.jsonl, and leaves out the ones nothing resolves to', function () {
    $candidatesBefore = collect(explode("\n", mb_trim((string) file_get_contents(test()->runs.'/20261130-120000/wikidata/candidates.jsonl'))))->map(fn (string $l) => json_decode($l, true))->keyBy('qid');
    $peopleBefore = collect(snapshotRows('people'))->pluck('qid')->all();
    expect($peopleBefore)->not->toContain('Q326159');

    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $people = collect(snapshotRows('people'))->keyBy('qid');
    $names = collect(snapshotRows('names'))->keyBy('qid');
    foreach (['Q326159', 'Q161089', 'Q69696822', 'Q7403894'] as $qid) {
        $row = $candidatesBefore[$qid];
        expect($people[$qid])->toBe(collect($row)->except('names')->all())
            ->and($people[$qid]['sitelinks'])->toBe(40)
            ->and($names[$qid]['names'])->toBe($row['names']);
    }
    expect($people->count())->toBe(count($peopleBefore) + 4);
});

it('resolves a scorer against the squad of the edition, an unresolved one stays a name on the review list', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $goals = collect(snapshotRows('openfootball/goals'));
    $review = collect(snapshotRows('review'))->where('source', 'openfootball');
    $unresolved = $goals->whereNull('scorer');

    expect($unresolved)->not->toBeEmpty();
    foreach ($unresolved->take(25) as $goal) {
        $line = $review->firstWhere('ref', $goal['ref']);
        expect($line)->not->toBeNull()
            ->and($line['kind'])->toBe('person')
            ->and($line['name'])->toBe($goal['scorer_name'])
            ->and($line['team'])->toBe($goal['team'])
            ->and($line['reason'])->toBeIn(['unresolved', 'ambiguous']);
    }
});

it('reads USA as the United States team through the alias "USA men\'s national soccer team", with no override', function () {
    $usa = fn () => collect(snapshotRows('openfootball/matches'))->filter(fn (array $m) => $m['season'] === '2022' && ($m['home'] === 'Q164134' || $m['away'] === 'Q164134'));

    [$status, $output] = runGithubFetch('openfootball');

    expect($status)->toBe(0, $output)
        ->and(File::get(test()->out.'/identity-overrides.jsonl'))->toBe('')
        ->and($usa())->toHaveCount(4)
        ->and(collect(snapshotRows('review'))->where('reason', 'unresolved_team')->pluck('name')->filter(fn (string $n) => str_contains($n, 'USA')))->toHaveCount(0);
});

it('reads a team named in the source by a reviewed `team:<name>` override, and without it lists both sides of its matches', function () {
    // The source calls Wales "Cymru"; no name of Q180857 says so.
    fakeGithub(['openfootball/worldcup.json/2022/worldcup-full.json' => replaceText('"Wales"', '"Cymru"')]);
    $wales = fn () => collect(snapshotRows('openfootball/matches'))->filter(fn (array $m) => $m['season'] === '2022' && ($m['home'] === 'Q180857' || $m['away'] === 'Q180857'));

    File::put(test()->out.'/identity-overrides.jsonl', json_encode(['source' => 'openfootball', 'ref' => 'team:Cymru', 'qid' => 'Q180857', 'evidence' => 'https://www.wikidata.org/wiki/Q180857'])."\n");
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output)
        ->and($wales())->toHaveCount(3);

    File::put(test()->out.'/identity-overrides.jsonl', '');
    File::deleteDirectory(test()->out.'/openfootball');
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output)
        ->and($wales())->toHaveCount(0);
    $review = collect(snapshotRows('review'))->where('source', 'openfootball');
    expect($review->where('reason', 'unresolved_team')->pluck('name')->filter(fn (string $n) => str_contains($n, 'Cymru')))->toHaveCount(3)
        ->and($review->where('kind', 'national_team')->where('reason', 'unresolved')->where('name', 'Cymru'))->toHaveCount(3);
});

it('lets an override for a match side resolve that side', function () {
    // The source calls the United States "Estados Unidos" in this edition; only the side with an override resolves.
    fakeGithub(['openfootball/worldcup.json/2022/worldcup-full.json' => replaceText('"USA"', '"Estados Unidos"')]);
    $matches = json_decode(File::get(GITHUB_FETCH_FIXTURES.'/openfootball/worldcup.json/2022/worldcup-full.json'), true)['matches'];
    $index = collect($matches)->search(fn (array $m) => $m['team1'] === 'USA' && $m['team2'] === 'Wales');
    $ref = WC22_JSON."#/matches/{$index}";
    File::put(test()->out.'/identity-overrides.jsonl', json_encode(['source' => 'openfootball', 'ref' => $ref.'#home', 'qid' => 'Q164134', 'evidence' => 'https://example.org/usa'])."\n");

    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $written = collect(snapshotRows('openfootball/matches'))->keyBy('ref');
    expect($written[$ref]['home'])->toBe('Q164134')
        ->and($written[$ref]['away'])->toBe('Q180857')
        ->and($written)->not->toHaveKey(WC22_JSON.'#/matches/'.collect($matches)->search(fn (array $m) => $m['team1'] === 'England' && $m['team2'] === 'USA'));
});

it('lets an override for a scorer win over the name, and the goal is no longer on the review list', function () {
    $matches = json_decode(File::get(GITHUB_FETCH_FIXTURES.'/openfootball/worldcup.json/1954/worldcup-full.json'), true)['matches'];
    $final = collect($matches)->search(fn (array $m) => $m['team1'] === 'West Germany' && $m['team2'] === 'Hungary');
    $ref = 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:1954/worldcup-full.json#/matches/'.$final.'/goals1/0';
    File::put(test()->out.'/identity-overrides.jsonl', json_encode(['source' => 'openfootball', 'ref' => $ref, 'qid' => 'Q326159', 'evidence' => 'https://example.org/morlock'])."\n");

    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $goal = collect(snapshotRows('openfootball/goals'))->firstWhere('ref', $ref);
    expect($goal['scorer'])->toBe('Q326159')
        ->and($goal['scorer_name'])->toBe('Max MORLOCK')
        ->and(collect(snapshotRows('review'))->pluck('ref'))->not->toContain($ref);
});

it('refuses an override that names a QID the snapshot does not hold, and writes nothing', function () {
    File::put(test()->out.'/identity-overrides.jsonl', json_encode(['source' => 'openfootball', 'ref' => 'x', 'qid' => 'Q999999999', 'evidence' => 'https://example.org'])."\n");
    $before = snapshotContents();

    [$status, $output] = runGithubFetch('openfootball');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('Q999999999')
        ->and(snapshotContents())->toBe($before);
});

it('rewrites only its own source\'s lines in review.jsonl', function () {
    $other = ['source' => 'martj42', 'ref' => 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:results.csv#L37780', 'kind' => 'match', 'name' => 'Iraqi Kurdistan v Arameans Suryoye', 'team' => null, 'date' => '2014-06-01', 'reason' => 'unresolved_team', 'candidates' => []];
    $stale = ['source' => 'openfootball', 'ref' => 'stale', 'kind' => 'person', 'name' => 'Stale', 'team' => null, 'date' => null, 'reason' => 'unresolved', 'candidates' => []];
    File::put(test()->out.'/review.jsonl', json_encode($other)."\n".json_encode($stale)."\n");

    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $review = collect(snapshotRows('review'));
    expect($review->where('source', 'martj42')->values()->all())->toBe([$other])
        ->and($review->pluck('ref'))->not->toContain('stale')
        ->and($review->where('source', 'openfootball'))->not->toBeEmpty();
    foreach ($review as $row) {
        expect(array_keys($row))->toBe(SnapshotWriter::KEYS['review'])
            ->and($row['kind'])->toBeIn(['person', 'club', 'national_team', 'match', 'goal'])
            ->and($row['reason'])->toBeIn(['unresolved', 'ambiguous', 'conflicting', 'unresolved_team', 'duplicate', 'undated', 'unreadable']);
    }
});

it('leaves a match without a day-precision date out and lists it as undated', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $undated = collect(snapshotRows('review'))->where('source', 'openfootball')->where('reason', 'undated');

    expect($undated)->not->toBeEmpty()
        ->and($undated->every(fn (array $row) => $row['kind'] === 'match' && $row['date'] === null && str_contains($row['ref'], 'euro@')))->toBeTrue()
        ->and(collect(snapshotRows('openfootball/matches'))->pluck('date')->contains(null))->toBeFalse()
        ->and($output)->toContain('undated');
});

it('drops a manager from the squads silently and lists no other line unless it cannot be read', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    $unreadable = collect(snapshotRows('review'))->where('reason', 'unreadable');
    foreach ($unreadable as $row) {
        expect($row['name'])->not->toContain('manager');
    }
});

it('keeps the committed retrieved dates so a second run changes no byte', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);
    $first = snapshotContents();

    $this->travelTo(now()->addDays(3));
    [$status, $output] = runGithubFetch('openfootball');

    expect($status)->toBe(0, $output)
        ->and(snapshotContents())->toBe($first);
});

it('prints, per fetched file, the rows read and skipped, the resolution counts, the review lines and the row and byte table', function () {
    [$status, $output] = runGithubFetch('openfootball');
    expect($status)->toBe(0, $output);

    expect($output)->toContain('football.json/2015-16/en.1.json')
        ->and($output)->toContain('380 rows read')
        ->and($output)->toMatch('/national_team: \d+ resolved \(tier [^)]*\), \d+ ambiguous, \d+ unresolved/')
        ->and($output)->toMatch('/club: \d+ resolved/')
        ->and($output)->toMatch('/person: \d+ resolved/')
        ->and($output)->toMatch('/\d+ review lines written/');

    foreach (['openfootball/matches.jsonl', 'openfootball/goals.jsonl', 'openfootball/squads.jsonl', 'review.jsonl', 'people.jsonl', 'names.jsonl'] as $file) {
        $path = test()->out.'/'.$file;
        expect($output)->toMatch('/'.preg_quote($file, '/').'\s+\|\s+'.mb_substr_count(File::get($path), "\n").'\s+\|\s+'.filesize($path).'/');
    }
});

it('writes nothing and fails with one line when a file cannot be downloaded', function () {
    fakeGithubStatus(500);
    $before = snapshotContents();

    [$status, $output] = runGithubFetch('openfootball');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('Nothing written')
        ->and(snapshotContents())->toBe($before);
});
