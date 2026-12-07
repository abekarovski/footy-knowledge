<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\CatalogueSync;
use App\Catalogue\EntityWriter;
use App\Content\Generation\ClubClues;
use App\Content\Generation\Clue;
use App\Content\Generation\StepCandidate;
use App\Content\Generation\StepSources;
use App\Enums\Confirmation;
use App\Enums\Stage;
use App\Models\ClubStadium;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\FootballMatch;
use App\Models\Honour;
use App\Models\Spell;
use Tests\Fixtures\CatalogueFixture;

// The clues of a club, from a fixture snapshot written here and synced with the real catalogue sync: Testville
// Athletic (Q770000200) with its stadiums, players and Champions League editions, and a small club, Visitors
// (Q770000210), that wins and loses the finals Testville does not.

afterEach(function () {
    CatalogueFixture::cleanup();
});

const KCL_CL = 'openfootball/champions-league@abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef';

const KCL_CLUB = 'Q770000200';
const KCL_VISITORS = 'Q770000210';

/**
 * @param  list<array{stadium: string, from_year: int|null, to_year: int|null}>  $stadiums
 * @return array<string, mixed>
 */
function kclClub(string $qid, string $name, int $sitelinks, ?string $nation = 'Q770000001', ?string $city = 'Testville', ?int $founded = 1902, array $stadiums = []): array
{
    return ['qid' => $qid, 'name' => $name, 'nation' => $nation, 'city' => $city, 'founded_year' => $founded, 'stadiums' => $stadiums, 'sitelinks' => $sitelinks];
}

/** @return array{stadium: string, from_year: int|null, to_year: int|null} */
function kclHome(string $stadium, ?int $from, ?int $to = null): array
{
    return ['stadium' => $stadium, 'from_year' => $from, 'to_year' => $to];
}

/** @return array<string, mixed> */
function kclStadium(string $qid, string $name, int $sitelinks): array
{
    return ['qid' => $qid, 'name' => $name, 'nation' => 'Q770000001', 'city' => null, 'capacity' => null, 'opened_year' => null, 'sitelinks' => $sitelinks];
}

/** @return array<string, mixed> a person with one spell */
function kclPerson(string $qid, string $name, int $sitelinks, string $start, ?string $end, string $club = KCL_CLUB, ?int $apps = null, ?int $goals = null, ?string $position = null): array
{
    return ['qid' => $qid, 'name' => $name, 'born' => null, 'nation' => null, 'position' => $position, 'spells' => [
        ['team' => $club, 'start' => $start, 'end' => $end, 'loan' => false, 'league_apps' => $apps, 'league_goals' => $goals, 'ref' => "$qid\$spell-1", 'retrieved' => '2026-12-01'],
    ], 'sitelinks' => $sitelinks];
}

/** @return array<string, mixed> a Champions League edition both clubs played in, its winner as Wikidata gives it */
function kclEdition(string $qid, string $season, int $sitelinks, ?string $winner = null): array
{
    return ['qid' => $qid, 'competition' => 'Q18756', 'season' => $season, 'start' => null, 'end' => null,
        'winner' => $winner === null ? null : ['team' => $winner, 'ref' => "$qid\$winner"],
        'teams' => [['team' => KCL_CLUB, 'ref' => "$qid\$team-1"], ['team' => KCL_VISITORS, 'ref' => "$qid\$team-2"]],
        'ref' => "$qid\$edition", 'retrieved' => '2026-12-01', 'sitelinks' => $sitelinks];
}

/**
 * The openfootball final of a season: its winner is the home side.
 *
 * @return array<string, mixed>
 */
function kclFinal(string $season, string $date, string $winner, string $loser): array
{
    return ['competition' => 'champions_league', 'season' => $season, 'round' => 'Final', 'date' => $date, 'home' => $winner, 'away' => $loser,
        'score' => [2, 0], 'ht' => null, 'et' => null, 'pens' => null, 'ref' => KCL_CL.":$season/cl.txt#L10", 'retrieved' => '2026-12-01'];
}

/**
 * An openfootball match of the Champions League.
 *
 * @param  array{int, int}  $score
 * @param  array{int, int}|null  $pens
 * @return array<string, mixed>
 */
function kclMatch(string $season, string $round, string $date, string $home, string $away, array $score, int $line, ?array $pens = null): array
{
    return ['competition' => 'champions_league', 'season' => $season, 'round' => $round, 'date' => $date, 'home' => $home, 'away' => $away,
        'score' => $score, 'ht' => null, 'et' => null, 'pens' => $pens, 'ref' => KCL_CL.":$season/cl.txt#L$line", 'retrieved' => '2026-12-01'];
}

/**
 * Syncs the fixture of this file. Testville won 2014-15, 2016-17, 2017-18 and 2025-26; the 2010-11 winner is disputed
 * (Wikidata says Testville, openfootball Visitors).
 *
 * @param  array<string, list<array<string, mixed>>>  $files  replaces whole files of the fixture
 */
function kclSync(array $files = []): void
{
    $files += [
        'nations' => [['qid' => 'Q770000001', 'name' => 'Testland', 'fifa_code' => null, 'confederation' => 'UEFA', 'sitelinks' => 150]],
        'stadiums' => [
            kclStadium('Q770000501', 'Old Ground', 99),
            kclStadium('Q770000502', 'West Ground', 35),
            kclStadium('Q770000503', 'New Ground', 45),
        ],
        'clubs' => [
            kclClub(KCL_CLUB, 'Testville Athletic', 55, stadiums: [
                kclHome('Q770000501', 1902, 1990), kclHome('Q770000502', 1990), kclHome('Q770000503', 2001),
            ]),
            kclClub(KCL_VISITORS, 'Visitors', 10),
        ],
        'people' => [
            kclPerson('Q770000101', 'Ann One', 60, '2001', '2003', apps: 60, goals: 20),
            kclPerson('Q770000102', 'Bea Two', 60, '1999', '2000', apps: 40, goals: 9),
            kclPerson('Q770000103', 'Cat Three', 120, '2005', '2005'),
            kclPerson('Q770000104', 'Dee Four', 49, '1990', '1991'),
            kclPerson('Q770000105', 'Eve Five', 130, '2010', null),
            kclPerson('Q770000106', 'Fay Six', 55, '1995', '1996', KCL_VISITORS),
        ],
        'competitions' => [['qid' => 'Q18756', 'name' => 'UEFA Champions League', 'type' => 'continental', 'nation' => null, 'sitelinks' => 90]],
        'editions' => [
            kclEdition('Q770000410', '2010-11', 5, KCL_CLUB),
            kclEdition('Q770000411', '2011-12', 60),
            kclEdition('Q770000412', '2012-13', 15),
            kclEdition('Q770000414', '2014-15', 30, KCL_CLUB),
            kclEdition('Q770000415', '2015-16', 20),
            kclEdition('Q770000416', '2016-17', 25, KCL_CLUB),
            kclEdition('Q770000417', '2017-18', 10, KCL_CLUB),
            kclEdition('Q770000425', '2025-26', 1, KCL_CLUB),
        ],
        'openfootball/matches' => [
            kclFinal('2010-11', '2011-05-28', KCL_VISITORS, KCL_CLUB),
            kclFinal('2017-18', '2018-05-26', KCL_CLUB, KCL_VISITORS),
            kclMatch('2012-13', 'Group A', '2012-10-02', KCL_CLUB, KCL_VISITORS, [4, 0], 20),
            kclMatch('2015-16', 'Group B', '2015-10-14', KCL_CLUB, KCL_VISITORS, [3, 0], 21),
            kclMatch('2011-12', 'Group A', '2011-10-05', KCL_CLUB, KCL_VISITORS, [2, 0], 22),
            // Not a win of the club.
            kclMatch('2012-13', 'Group A', '2013-03-02', KCL_VISITORS, KCL_CLUB, [5, 0], 23),
        ],
    ];
    $required = ['nations', 'stadiums', 'clubs', 'people'];
    $changes = array_fill_keys(['team_names', 'names', 'national_teams', 'review', 'identity-overrides', 'openfootball/goals', 'openfootball/squads',
        'martj42/matches', 'martj42/goals', 'martj42/shootouts', 'martj42/team_names'], null);

    foreach (['nations', 'stadiums', 'clubs', 'people', 'competitions', 'editions', 'openfootball/matches'] as $file) {
        $rows = $files[$file];
        $changes[$file] = $rows === [] && ! in_array($file, $required, true) ? null : fn (): array => $rows;
    }

    app(CatalogueSync::class)->run(CatalogueSnapshot::load(CatalogueFixture::make($changes)));
}

function kclId(string $qid): int
{
    return (int) Entity::query()->where('wikidata_qid', $qid)->value('id');
}

/**
 * Sets columns of a team's row of an edition, which no catalogue source gives, through the catalogue writer.
 *
 * @param  array<string, mixed>  $columns
 */
function kclTeamRow(string $edition, array $columns, string $team = KCL_CLUB): void
{
    $id = kclId($edition);
    $teamId = kclId($team);
    $rows = EditionTeam::query()->where('edition_id', $id)->get()->map(function (EditionTeam $row) use ($teamId, $columns): array {
        $existing = EntityWriter::editionTeamRow($row);

        return $row->team_id === $teamId ? [...$existing, ...$columns] : $existing;
    })->values()->all();

    app(EntityWriter::class)->replaceEditionTeams($id, $rows);
}

/** Sets the stage a team reached in an edition. */
function kclStage(string $edition, Stage $stage, ?Confirmation $confirmation = Confirmation::Single, string $team = KCL_CLUB): void
{
    kclTeamRow($edition, ['stage' => $stage, 'confirmation' => $confirmation], $team);
}

function kclStages(): void
{
    kclStage('Q770000411', Stage::Final);
    kclStage('Q770000412', Stage::SemiFinal);
    kclStage('Q770000415', Stage::Final);
    // Not a clue: Testville won it, and a quarter-final is no row of the ladder.
    kclStage('Q770000416', Stage::Final);
    kclStage('Q770000414', Stage::QuarterFinal);
    kclTeamRow('Q770000411', ['position' => 2]);
}

/** @return list<StepCandidate> */
function kclCandidates(?int $asOfYear = 2026, int $min = 50): array
{
    return (new ClubClues(new StepSources))->candidates(['player' => 50, 'club' => $min, 'nation' => 60, 'stadium' => 30, 'competition' => 80], $asOfYear);
}

function kclCandidate(string $qid = KCL_CLUB, ?int $asOfYear = 2026): StepCandidate
{
    $found = array_values(array_filter(kclCandidates($asOfYear), fn (StepCandidate $candidate): bool => $candidate->qid === $qid));
    expect($found)->toHaveCount(1);

    return $found[0];
}

/** @return list<string> the texts of the clues of one type */
function kclTexts(StepCandidate $candidate, string $type): array
{
    return array_values(array_map(
        fn (Clue $clue): string => $clue->text,
        array_filter($candidate->clues, fn (Clue $clue): bool => $clue->type === $type),
    ));
}

/** @return list<string> the texts of the clues of one rank */
function kclRankTexts(StepCandidate $candidate, int $rank): array
{
    return array_values(array_map(
        fn (Clue $clue): string => $clue->text,
        array_filter($candidate->clues, fn (Clue $clue): bool => $clue->rank === $rank),
    ));
}

/** @return list<Clue> */
function kclClues(StepCandidate $candidate, string $type): array
{
    return array_values(array_filter($candidate->clues, fn (Clue $clue): bool => $clue->type === $type));
}

it('makes every row of the club ladder with its exact text', function () {
    kclSync();
    kclStages();

    $candidate = kclCandidate();

    expect([$candidate->kind, $candidate->qid, $candidate->name, $candidate->sitelinks, $candidate->aliases, $candidate->nation, $candidate->tags])
        ->toBe(['club', KCL_CLUB, 'Testville Athletic', 55, ['Testville Athletic'], null, []])
        ->and(array_map(fn (Clue $clue): array => [$clue->type, $clue->rank, $clue->text, $clue->sitelinks, $clue->tags], $candidate->clues))->toBe([
            ['stage', 1, 'Reached the semi-finals of the 2012-13 UEFA Champions League', 15, ['Q18756']],
            ['result', 2, 'Beat Visitors 3-0 in the 2015-16 UEFA Champions League', 10, ['Q18756']],
            ['final', 3, 'Beat Visitors 2-0 in the final of the 2017-18 UEFA Champions League', 10, ['Q18756']],
            ['runner_up', 4, 'Finished second in the 2011-12 UEFA Champions League', 60, ['Q18756']],
            ['honour', 5, 'Won the 2016-17 UEFA Champions League', 25, ['Q18756']],
            ['founded', 6, 'Founded in 1902', 0, []],
            ['top_scorer', 7, 'Ann One scored 20 league goals for them from 2001 to 2003', 60, []],
            ['place', 8, 'Based in Testville, Testland', 150, ['Q770000001']],
            ['stadium', 9, 'Plays its home games at New Ground', 45, ['Q770000503']],
            ['player', 10, 'Cat Three played for them in 2005', 120, []],
        ]);
});

it('gives every clue its fact, keys and first clue predicate, and none to a clue that names a person', function () {
    kclSync();
    kclStages();

    $rows = array_map(fn (Clue $clue): array => [$clue->type, $clue->fact, $clue->keys, $clue->match], kclCandidate()->clues);

    expect($rows)->toBe([
        ['stage', 'edition:Q770000412', ['edition:Q770000412'], ['rule' => 'stage', 'edition' => 'Q770000412', 'stage' => 'semi_final']],
        ['result', 'edition:Q770000415', ['edition:Q770000415', 'entity:Q770000210'],
            ['rule' => 'result', 'edition' => 'Q770000415', 'opponent' => 'Q770000210', 'for' => 3, 'against' => 0]],
        ['final', 'edition:Q770000417', ['edition:Q770000417', 'entity:Q770000210'],
            ['rule' => 'final', 'edition' => 'Q770000417', 'opponent' => 'Q770000210', 'won' => 1]],
        ['runner_up', 'edition:Q770000411', ['edition:Q770000411'], ['rule' => 'runner_up', 'edition' => 'Q770000411']],
        ['honour', 'edition:Q770000416', ['edition:Q770000416'], ['rule' => 'honour', 'edition' => 'Q770000416']],
        ['founded', 'founded', [], ['rule' => 'founded', 'year' => 1902]],
        ['top_scorer', 'scorer:Q770000101', ['entity:Q770000101'], null],
        ['place', 'place', ['place', 'entity:Q770000001'], ['rule' => 'place', 'city' => 'Testville', 'nation' => 'Q770000001']],
        ['stadium', 'stadium:Q770000503', ['entity:Q770000503'], ['rule' => 'stadium', 'stadium' => 'Q770000503']],
        ['player', 'player:Q770000103', ['entity:Q770000103'], null],
    ]);

    $keys = array_merge(...array_map(fn (Clue $clue): array => array_filter($clue->keys, fn (string $key): bool => str_starts_with($key, 'edition:')), kclCandidate()->clues));
    expect(array_unique($keys))->toHaveCount(count($keys));
});

it('makes one clue of each type and no clue of a removed type', function () {
    kclSync();
    kclStages();

    $types = array_map(fn (Clue $clue): string => $clue->type, kclCandidate()->clues);

    expect(array_unique($types))->toHaveCount(count($types))
        ->and(array_intersect($types, ['city', 'nation']))->toBe([]);
});

it('cites the rows and columns each clue stands on', function () {
    kclSync();
    kclStages();

    $sources = [];
    foreach (kclCandidate()->clues as $clue) {
        $sources[$clue->type] = $clue->sources;
    }
    $item = fn (string $qid, string $note): array => ['url' => "https://www.wikidata.org/wiki/$qid", 'note' => $note];
    $column = fn (string $property): array => [$item(KCL_CLUB, "Wikidata $property: ".KCL_CLUB)];
    $match = fn (string $season): array => ['url' => "https://github.com/openfootball/champions-league/blob/abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef/$season/cl.txt#L".($season === '2017-18' ? '10' : '21'),
        'note' => 'openfootball match: '.KCL_CL.":$season/cl.txt#L".($season === '2017-18' ? '10' : '21').', retrieved 2026-12-01'];

    expect($sources['top_scorer'])->toBe([$item('Q770000101', 'Wikidata P54: Q770000101$spell-1, retrieved 2026-12-01')])
        ->and($sources['player'])->toBe([$item('Q770000103', 'Wikidata P54: Q770000103$spell-1, retrieved 2026-12-01')])
        ->and($sources['founded'])->toBe($column('P571'))
        ->and($sources['place'])->toBe($column('P159/P131/P17'))
        // The sync writes club stadiums without a reference: the club's page is cited.
        ->and($sources['stadium'])->toBe($column('P115'))
        // Both sources give the club's team of 2012-13 (openfootball by its matches).
        ->and($sources['stage'])->toBe([
            $item('Q770000412', 'Wikidata P1923: Q770000412$team-1, retrieved 2026-12-01'),
            ['url' => 'https://github.com/openfootball/champions-league/blob/abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef/2012-13/cl.txt#L20',
                'note' => 'openfootball team: '.KCL_CL.':2012-13/cl.txt#L20, retrieved 2026-12-01'],
        ])
        ->and($sources['honour'])->toBe([$item('Q770000416', 'Wikidata P1346: Q770000416$winner, retrieved 2026-12-01')])
        ->and($sources['result'])->toBe([$match('2015-16')])
        ->and($sources['final'])->toBe([$match('2017-18')]);
});

it('cites the row of a home stadium that has a reference', function () {
    kclSync();
    ClubStadium::query()->where('stadium_id', kclId('Q770000503'))->update([
        'source' => 'wikidata', 'source_ref' => 'Q770000200$venue-1', 'retrieved_at' => '2026-11-30', 'confirmation' => 'single',
    ]);

    $stadium = kclClues(kclCandidate(), 'stadium')[0];

    expect($stadium->sources)->toBe([['url' => 'https://www.wikidata.org/wiki/Q770000200', 'note' => 'Wikidata P115: Q770000200$venue-1, retrieved 2026-11-30']]);
});

it('takes the most sitelinked current home, on a tie the lower QID number', function () {
    kclSync(['stadiums' => [kclStadium('Q770000501', 'Old Ground', 99), kclStadium('Q770000502', 'West Ground', 45), kclStadium('Q770000503', 'New Ground', 45)]]);

    expect(kclTexts(kclCandidate(), 'stadium'))->toBe(['Plays its home games at West Ground']);

    ClubStadium::query()->where('stadium_id', kclId('Q770000502'))->update(['confirmation' => Confirmation::Conflicting->value]);
    expect(kclTexts(kclCandidate(), 'stadium'))->toBe(['Plays its home games at New Ground']);

    ClubStadium::query()->update(['to_year' => 2020]);
    expect(kclTexts(kclCandidate(), 'stadium'))->toBe([]);
});

it('takes the editions of the five edition types in turn, each the least known one no harder type took', function () {
    kclSync();
    kclStages();

    // Every edition type is offered the same editions: none is named twice.
    $editions = array_map(fn (Clue $clue): string => $clue->fact, array_filter(kclCandidate()->clues, fn (Clue $clue): bool => str_starts_with($clue->fact, 'edition:')));

    expect($editions)->toBe(['edition:Q770000412', 'edition:Q770000415', 'edition:Q770000417', 'edition:Q770000411', 'edition:Q770000416']);

    // The result and the final do not need a title.
    Honour::query()->delete();
    expect(kclTexts(kclCandidate(), 'result'))->toBe(['Beat Visitors 3-0 in the 2015-16 UEFA Champions League'])
        ->and(kclTexts(kclCandidate(), 'honour'))->toBe([]);
});

it('gives the final as a lost final, a win by score or a win on penalties', function () {
    $final = fn (array $line): array => ['openfootball/matches' => [$line]];

    kclSync($final(kclMatch('2017-18', 'Final', '2018-05-26', KCL_VISITORS, KCL_CLUB, [1, 0], 10)));
    expect(kclTexts(kclCandidate(), 'final'))->toBe([])
        // Testville won 2017-18, so its lost final of that edition is no clue.
        ->and(kclClues(kclCandidate(), 'final'))->toBe([]);

    kclSync($final(kclMatch('2015-16', 'Final', '2016-05-28', KCL_VISITORS, KCL_CLUB, [1, 0], 10)));
    $lost = kclClues(kclCandidate(), 'final')[0];
    expect($lost->text)->toBe('Lost the final of the 2015-16 UEFA Champions League to Visitors')
        ->and($lost->match)->toBe(['rule' => 'final', 'edition' => 'Q770000415', 'opponent' => 'Q770000210', 'won' => 0])
        ->and($lost->keys)->toBe(['edition:Q770000415', 'entity:Q770000210']);

    kclSync($final(kclMatch('2015-16', 'Final', '2016-05-28', KCL_VISITORS, KCL_CLUB, [1, 1], 10, [4, 2])));
    expect(kclClues(kclCandidate(), 'final')[0]->text)->toBe('Lost the final of the 2015-16 UEFA Champions League to Visitors');

    kclSync($final(kclMatch('2015-16', 'Final', '2016-05-28', KCL_CLUB, KCL_VISITORS, [1, 1], 10, [4, 2])));
    expect(kclClues(kclCandidate(), 'final')[0]->text)->toBe('Beat Visitors on penalties in the final of the 2015-16 UEFA Champions League');

    kclSync($final(kclMatch('2015-16', 'Final', '2016-05-28', KCL_VISITORS, KCL_CLUB, [3, 2], 10)));
    expect(kclClues(kclCandidate(), 'final')[0]->text)->toBe('Lost the final of the 2015-16 UEFA Champions League to Visitors');

    // A final won by score is also a win: the result takes the edition unless a wider win of another one comes first.
    kclSync(['openfootball/matches' => [
        kclMatch('2015-16', 'Final', '2016-05-28', KCL_VISITORS, KCL_CLUB, [2, 3], 10),
        kclMatch('2012-13', 'Group A', '2012-10-02', KCL_CLUB, KCL_VISITORS, [4, 0], 20),
    ]]);
    expect(kclTexts(kclCandidate(), 'result'))->toBe(['Beat Visitors 4-0 in the 2012-13 UEFA Champions League'])
        ->and(kclTexts(kclCandidate(), 'final'))->toBe(['Beat Visitors 3-2 in the final of the 2015-16 UEFA Champions League']);

    kclSync($final(kclMatch('2015-16', 'Final', '2016-05-28', KCL_VISITORS, KCL_CLUB, [2, 3], 10)));
    expect(kclTexts(kclCandidate(), 'result'))->toBe(['Beat Visitors 3-2 in the 2015-16 UEFA Champions League'])
        ->and(kclTexts(kclCandidate(), 'final'))->toBe([]);
});

it('gives no final that has no winner', function () {
    kclSync(['openfootball/matches' => [kclMatch('2015-16', 'Final', '2016-05-28', KCL_CLUB, KCL_VISITORS, [1, 1], 10)]]);

    expect(kclClues(kclCandidate(), 'final'))->toBe([]);
});

it('uses single, confirmed and unclassified facts and none a conflicting row contradicts', function () {
    kclSync();
    kclStage('Q770000411', Stage::Final, null);
    kclStage('Q770000412', Stage::SemiFinal);
    // Another team's conflicting row in the 2012-13 edition puts its stages in doubt.
    kclStage('Q770000412', Stage::Final, Confirmation::Conflicting, KCL_VISITORS);
    kclStage('Q770000415', Stage::Final, Confirmation::Confirmed);
    Honour::query()->where('edition_id', kclId('Q770000417'))->update(['confirmation' => null]);
    Spell::query()->where('person_id', kclId('Q770000101'))->update(['confirmation' => Confirmation::Conflicting->value]);
    Spell::query()->where('person_id', kclId('Q770000102'))->update(['confirmation' => null]);
    Spell::query()->where('person_id', kclId('Q770000103'))->update(['confirmation' => Confirmation::Confirmed->value]);

    $candidate = kclCandidate();

    expect(Honour::query()->where('edition_id', kclId('Q770000410'))->value('confirmation'))->toBe(Confirmation::Conflicting)
        // 2012-13 is in doubt: the least known edition left is 2015-16 (20), then 2011-12 (60).
        ->and(kclTexts($candidate, 'stage'))->toBe(['Reached the final of the 2015-16 UEFA Champions League'])
        ->and(kclTexts($candidate, 'top_scorer'))->toBe(['Bea Two scored 9 league goals for them from 1999 to 2000'])
        ->and(kclTexts($candidate, 'player'))->toBe(['Cat Three played for them in 2005'])
        // The disputed 2010-11 title would be the least sitelinked one.
        ->and(kclTexts($candidate, 'honour'))->toBe(['Won the 2016-17 UEFA Champions League']);
});

it('gives no result of a conflicting match, of a disputed edition or of a match without a citable source', function () {
    kclSync();
    kclStages();
    FootballMatch::query()->where('home_score', 3)->update(['confirmation' => Confirmation::Conflicting->value]);

    expect(kclTexts(kclCandidate(), 'result'))->toBe(['Beat Visitors 2-0 in the 2011-12 UEFA Champions League']);

    // The final of 2017-18 is a win too (2-0): the result takes it once the 2011-12 one is out.
    FootballMatch::query()->where('home_score', 2)->where('round', 'Group A')->update(['source_ref' => 'not a reference']);
    expect(kclTexts(kclCandidate(), 'result'))->toBe(['Beat Visitors 2-0 in the 2017-18 UEFA Champions League']);

    FootballMatch::query()->where('home_score', 2)->update(['source_ref' => 'not a reference']);
    expect(kclTexts(kclCandidate(), 'result'))->toBe([]);
});

it('takes the widest win of an edition, then the more goals', function () {
    kclSync(['openfootball/matches' => [
        kclMatch('2015-16', 'Group A', '2015-10-14', KCL_CLUB, KCL_VISITORS, [2, 0], 21),
        kclMatch('2015-16', 'Group A', '2015-11-14', KCL_VISITORS, KCL_CLUB, [0, 3], 22),
        kclMatch('2015-16', 'Group A', '2015-12-14', KCL_CLUB, KCL_VISITORS, [4, 1], 23),
    ]]);

    expect(kclTexts(kclCandidate(), 'result'))->toBe(['Beat Visitors 4-1 in the 2015-16 UEFA Champions League']);

    FootballMatch::query()->where('home_score', 4)->update(['confirmation' => Confirmation::Conflicting->value]);
    expect(kclTexts(kclCandidate(), 'result'))->toBe(['Beat Visitors 3-0 in the 2015-16 UEFA Champions League']);
});

it('takes edition clues only from editions that ended before the as-of year', function () {
    kclSync();
    kclStages();

    expect(kclTexts(kclCandidate(asOfYear: 2018), 'honour'))->toBe(['Won the 2016-17 UEFA Champions League'])
        ->and(kclTexts(kclCandidate(asOfYear: 2018), 'final'))->toBe([])
        ->and(kclTexts(kclCandidate(asOfYear: 2013), 'stage'))->toBe(['Reached the final of the 2011-12 UEFA Champions League'])
        // The only edition with a win is the one the stage took.
        ->and(kclTexts(kclCandidate(asOfYear: 2013), 'result'))->toBe([]);

    $none = kclCandidate(asOfYear: null);
    $types = array_map(fn (Clue $clue): string => $clue->type, $none->clues);

    expect(array_intersect($types, ['stage', 'result', 'final', 'runner_up', 'honour']))->toBe([])
        ->and(kclTexts($none, 'founded'))->toBe(['Founded in 1902']);
});

it('names only players at or above the player threshold, once their spell ended', function () {
    kclSync(['people' => [
        kclPerson('Q770000104', 'Dee Four', 49, '1990', '1991', apps: 30, goals: 10),
        kclPerson('Q770000105', 'Eve Five', 130, '2010', null, apps: 30, goals: 10),
        kclPerson('Q770000107', 'Gia Seven', 50, '1980', '1981'),
    ]]);

    $candidate = kclCandidate();

    // Gia Seven has no league goals: she is the player clue, and nobody is the top scorer.
    expect(kclTexts($candidate, 'player'))->toBe(['Gia Seven played for them from 1980 to 1981'])
        ->and(kclTexts($candidate, 'top_scorer'))->toBe([]);
});

it('names the player with the most league goals in a spell, a different person from the player clue', function () {
    kclSync(['people' => [
        kclPerson('Q770000101', 'Ann One', 60, '2001', '2003', apps: 60, goals: 20),
        kclPerson('Q770000102', 'Bea Two', 70, '1999', '2000', apps: 60, goals: 20),
        kclPerson('Q770000103', 'Cat Three', 80, '2005', '2005', apps: 60, goals: 2),
    ]]);

    $candidate = kclCandidate();

    // The goals tie: the lower QID number.
    expect(kclTexts($candidate, 'top_scorer'))->toBe(['Ann One scored 20 league goals for them from 2001 to 2003'])
        ->and(kclTexts($candidate, 'player'))->toBe(['Cat Three played for them in 2005']);
});

it('says goal in the singular and gives no goals that cannot be true', function () {
    kclSync(['people' => [
        kclPerson('Q770000101', 'Ann One', 60, '2001', '2003', apps: 60, goals: 1),
        // A defender with more than half a goal a match: not true.
        kclPerson('Q770000102', 'Bea Two', 70, '1999', '2000', apps: 20, goals: 15, position: 'defender'),
        // More goals than matches.
        kclPerson('Q770000103', 'Cat Three', 80, '2005', '2005', apps: 5, goals: 9),
    ]]);

    expect(kclTexts(kclCandidate(), 'top_scorer'))->toBe(['Ann One scored 1 league goal for them from 2001 to 2003']);
});

it('names no player by a spell longer than 30 years', function (string $end, array $texts) {
    kclSync(['people' => [kclPerson('Q770000107', 'Gia Seven', 50, '1970', $end)]]);

    expect(kclTexts(kclCandidate(), 'player'))->toBe($texts);
})->with([
    '30 years' => ['2000', ['Gia Seven played for them from 1970 to 2000']],
    '31 years' => ['2001', []],
]);

it('names no player by a spell that started before they were born', function () {
    kclSync(['people' => [
        kclPerson('Q770000101', 'Ann One', 60, '2001', '2003', apps: 60, goals: 20),
        [...kclPerson('Q770000102', 'Bea Two', 70, '1999', '2000', apps: 60, goals: 10), 'born' => '1980-01-01'],
        [...kclPerson('Q770000103', 'Cat Three', 120, '1984', '2019', apps: 60, goals: 30), 'born' => '1989-08-14'],
    ]]);

    $candidate = kclCandidate();

    expect(kclTexts($candidate, 'top_scorer'))->toBe(['Ann One scored 20 league goals for them from 2001 to 2003'])
        ->and(kclTexts($candidate, 'player'))->toBe(['Bea Two played for them from 1999 to 2000']);
});

it('gives no founding year later than a season the club won or reached a final in', function (int $founded, array $texts) {
    kclSync(['clubs' => [kclClub(KCL_CLUB, 'Testville Athletic', 55, founded: $founded), kclClub(KCL_VISITORS, 'Visitors', 10)]]);

    expect(kclTexts(kclCandidate(), 'founded'))->toBe($texts);
})->with([
    // The first title that is not disputed is the one of 2014-15.
    'in the season of the first title' => [2015, ['Founded in 2015']],
    'after the first title' => [2016, []],
]);

it('gives no founding year later than a final the club lost', function () {
    kclSync(['clubs' => [kclClub(KCL_CLUB, 'Testville Athletic', 55, founded: 2013), kclClub(KCL_VISITORS, 'Visitors', 10)]]);
    kclStage('Q770000411', Stage::Final);

    expect(kclTexts(kclCandidate(), 'founded'))->toBe([]);
});

it('gives the place as the city and the nation, the nation alone or the city alone', function () {
    kclSync();
    $texts = fn (string $type): array => kclTexts(kclCandidate(), $type);

    expect($texts('place'))->toBe(['Based in Testville, Testland']);

    kclSync(['clubs' => [kclClub(KCL_CLUB, 'Testville Athletic', 55, city: null), kclClub(KCL_VISITORS, 'Visitors', 10)]]);
    $nation = kclClues(kclCandidate(), 'place')[0];
    expect($nation->text)->toBe('A club from Testland')
        ->and($nation->keys)->toBe(['place', 'entity:Q770000001'])
        ->and($nation->tags)->toBe(['Q770000001'])
        // Without a city the clue names no place a count could read.
        ->and($nation->match)->toBeNull();

    kclSync(['clubs' => [kclClub(KCL_CLUB, 'Testville Athletic', 55, nation: null), kclClub(KCL_VISITORS, 'Visitors', 10)]]);
    $city = kclClues(kclCandidate(), 'place')[0];
    expect($city->text)->toBe('Based in Testville')
        ->and($city->keys)->toBe(['place'])
        ->and($city->tags)->toBe([])
        ->and($city->sources)->toBe([['url' => 'https://www.wikidata.org/wiki/Q770000200', 'note' => 'Wikidata P159: Q770000200']])
        ->and($city->match)->toBe(['rule' => 'place', 'city' => 'Testville']);

    kclSync(['clubs' => [kclClub(KCL_CLUB, 'Testville Athletic', 55, nation: null, city: null), kclClub(KCL_VISITORS, 'Visitors', 10)]]);
    expect(kclTexts(kclCandidate(), 'place'))->toBe([]);
});

it('picks among equally sitelinked editions the lower QID number, then the earlier year', function () {
    kclSync([
        'editions' => [
            kclEdition('Q770000414', '2014-15', 20, KCL_CLUB), kclEdition('Q770000415', '2015-16', 20, KCL_CLUB),
            kclEdition('Q770000416', '2013-14', 20, KCL_CLUB),
        ],
        'openfootball/matches' => [],
    ]);

    expect(kclTexts(kclCandidate(), 'honour'))->toBe(['Won the 2014-15 UEFA Champions League']);
});

it('makes no clue of an empty column', function () {
    kclSync(['clubs' => [kclClub(KCL_CLUB, 'Testville Athletic', 55, null, null, null), kclClub(KCL_VISITORS, 'Visitors', 10)], 'people' => [], 'openfootball/matches' => []]);
    Honour::query()->delete();

    expect(kclCandidate()->clues)->toBe([]);
});

it('returns the clubs at or above the club threshold, by QID number', function () {
    kclSync(['clubs' => [kclClub('Q7700099', 'Small Numbers', 200), kclClub(KCL_CLUB, 'Testville Athletic', 50), kclClub(KCL_VISITORS, 'Visitors', 49)]]);

    expect(array_map(fn (StepCandidate $candidate): string => $candidate->qid, kclCandidates()))->toBe(['Q7700099', KCL_CLUB])
        ->and(kclCandidates(min: 201))->toBe([]);
});
