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
function kclPerson(string $qid, string $name, int $sitelinks, string $start, ?string $end, string $club = KCL_CLUB): array
{
    return ['qid' => $qid, 'name' => $name, 'born' => null, 'nation' => null, 'position' => null, 'spells' => [
        ['team' => $club, 'start' => $start, 'end' => $end, 'loan' => false, 'league_apps' => null, 'league_goals' => null, 'ref' => "$qid\$spell-1", 'retrieved' => '2026-12-01'],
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
            kclPerson('Q770000101', 'Ann One', 60, '2001', '2003'),
            kclPerson('Q770000102', 'Bea Two', 60, '1999', '2000'),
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

/** Sets the stage a team reached in an edition, which no catalogue source gives, through the catalogue writer. */
function kclStage(string $edition, Stage $stage, ?Confirmation $confirmation = Confirmation::Single, string $team = KCL_CLUB): void
{
    $id = kclId($edition);
    $teamId = kclId($team);
    $rows = EditionTeam::query()->where('edition_id', $id)->get()->map(function (EditionTeam $row) use ($teamId, $stage, $confirmation): array {
        $columns = EntityWriter::editionTeamRow($row);

        return $row->team_id === $teamId ? [...$columns, 'stage' => $stage, 'confirmation' => $confirmation] : $columns;
    })->values()->all();

    app(EntityWriter::class)->replaceEditionTeams($id, $rows);
}

function kclStages(): void
{
    kclStage('Q770000411', Stage::Final);
    kclStage('Q770000412', Stage::SemiFinal);
    kclStage('Q770000415', Stage::Final);
    // Not a clue: Testville won it, and a quarter-final is no row of the ladder.
    kclStage('Q770000416', Stage::Final);
    kclStage('Q770000414', Stage::QuarterFinal);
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

it('makes every row of the club ladder with its exact text', function () {
    kclSync();
    kclStages();

    $candidate = kclCandidate();

    expect([$candidate->kind, $candidate->qid, $candidate->name, $candidate->sitelinks, $candidate->aliases, $candidate->nation, $candidate->tags])
        ->toBe(['club', KCL_CLUB, 'Testville Athletic', 55, ['Testville Athletic'], null, []])
        ->and(array_map(fn (Clue $clue): array => [$clue->type, $clue->rank, $clue->text, $clue->sitelinks, $clue->tags], $candidate->clues))->toBe([
            ['player', 1, 'Ann One played for them from 2001 to 2003', 60, []],
            ['founded', 2, 'Founded in 1902', 0, []],
            ['stage', 3, 'Reached the semi-finals of the 2012-13 UEFA Champions League', 15, ['Q18756']],
            ['stage', 3, 'Reached the final of the 2015-16 UEFA Champions League', 20, ['Q18756']],
            ['honour', 4, 'Won the 2017-18 UEFA Champions League', 10, ['Q18756']],
            ['honour', 4, 'Won the 2016-17 UEFA Champions League', 25, ['Q18756']],
            ['city', 5, 'Based in Testville', 0, []],
            ['nation', 6, 'A club from Testland', 150, ['Q770000001']],
            ['stadium', 7, 'Plays its home games at New Ground', 45, ['Q770000503']],
            ['player', 8, 'Cat Three played for them in 2005', 120, []],
        ]);
});

it('gives every clue the catalogue fact it states', function () {
    kclSync();
    kclStages();

    $facts = array_map(fn (Clue $clue): array => [$clue->type, $clue->rank, $clue->fact], kclCandidate()->clues);

    expect($facts)->toBe([
        ['player', 1, 'player:Q770000101'],
        ['founded', 2, 'founded'],
        ['stage', 3, 'edition:Q770000412'],
        ['stage', 3, 'edition:Q770000415'],
        ['honour', 4, 'edition:Q770000417'],
        ['honour', 4, 'edition:Q770000416'],
        ['city', 5, 'city'],
        ['nation', 6, 'nation:Q770000001'],
        ['stadium', 7, 'stadium:Q770000503'],
        ['player', 8, 'player:Q770000103'],
    ])->and(array_unique(array_map(fn (array $row): string => $row[2], $facts)))->toHaveCount(count($facts));
});

it('cites the rows and columns each clue stands on', function () {
    kclSync();
    kclStages();

    $sources = [];
    foreach (kclCandidate()->clues as $clue) {
        $sources[$clue->text] = $clue->sources;
    }
    $item = fn (string $qid, string $note): array => ['url' => "https://www.wikidata.org/wiki/$qid", 'note' => $note];
    $column = fn (string $property): array => [$item(KCL_CLUB, "Wikidata $property: ".KCL_CLUB)];

    expect($sources['Ann One played for them from 2001 to 2003'])->toBe([$item('Q770000101', 'Wikidata P54: Q770000101$spell-1, retrieved 2026-12-01')])
        ->and($sources['Cat Three played for them in 2005'])->toBe([$item('Q770000103', 'Wikidata P54: Q770000103$spell-1, retrieved 2026-12-01')])
        ->and($sources['Founded in 1902'])->toBe($column('P571'))
        ->and($sources['Based in Testville'])->toBe($column('P159'))
        ->and($sources['A club from Testland'])->toBe($column('P159/P131/P17'))
        // The sync writes club stadiums without a reference: the club's page is cited.
        ->and($sources['Plays its home games at New Ground'])->toBe($column('P115'))
        ->and($sources['Reached the semi-finals of the 2012-13 UEFA Champions League'])->toBe([
            $item('Q770000412', 'Wikidata P1923: Q770000412$team-1, retrieved 2026-12-01'),
        ])
        ->and($sources['Won the 2016-17 UEFA Champions League'])->toBe([
            $item('Q770000416', 'Wikidata P1346: Q770000416$winner, retrieved 2026-12-01'),
        ])
        // Both sources give this winner.
        ->and($sources['Won the 2017-18 UEFA Champions League'])->toBe([
            $item('Q770000417', 'Wikidata P1346: Q770000417$winner, retrieved 2026-12-01'),
            ['url' => 'https://github.com/openfootball/champions-league/blob/abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef/2017-18/cl.txt#L10',
                'note' => 'openfootball winner: '.KCL_CL.':2017-18/cl.txt#L10, retrieved 2026-12-01'],
        ]);
});

it('cites the row of a home stadium that has a reference', function () {
    kclSync();
    ClubStadium::query()->where('stadium_id', kclId('Q770000503'))->update([
        'source' => 'wikidata', 'source_ref' => 'Q770000200$venue-1', 'retrieved_at' => '2026-11-30', 'confirmation' => 'single',
    ]);

    $stadium = array_values(array_filter(kclCandidate()->clues, fn (Clue $clue): bool => $clue->type === 'stadium'))[0];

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
        ->and(kclRankTexts($candidate, 1))->toBe(['Bea Two played for them from 1999 to 2000'])
        ->and(kclRankTexts($candidate, 8))->toBe(['Cat Three played for them in 2005'])
        // The disputed 2010-11 title would be the least sitelinked one.
        ->and(kclTexts($candidate, 'honour'))->toBe(['Won the 2017-18 UEFA Champions League', 'Won the 2016-17 UEFA Champions League'])
        ->and(kclTexts($candidate, 'stage'))->toBe(['Reached the final of the 2015-16 UEFA Champions League', 'Reached the final of the 2011-12 UEFA Champions League']);
});

it('takes edition clues only from editions that ended before the as-of year', function () {
    kclSync();
    kclStages();

    expect(kclTexts(kclCandidate(asOfYear: 2018), 'honour'))->toBe(['Won the 2016-17 UEFA Champions League', 'Won the 2014-15 UEFA Champions League'])
        ->and(kclTexts(kclCandidate(asOfYear: 2027), 'honour'))->toBe(['Won the 2025-26 UEFA Champions League', 'Won the 2017-18 UEFA Champions League'])
        ->and(kclTexts(kclCandidate(asOfYear: 2013), 'stage'))->toBe(['Reached the final of the 2011-12 UEFA Champions League'])
        ->and(kclTexts(kclCandidate(asOfYear: null), 'honour'))->toBe([])
        ->and(kclTexts(kclCandidate(asOfYear: null), 'stage'))->toBe([])
        ->and(kclTexts(kclCandidate(asOfYear: null), 'founded'))->toBe(['Founded in 1902']);
});

it('names only players at or above the player threshold, once their spell ended', function () {
    kclSync(['people' => [
        kclPerson('Q770000104', 'Dee Four', 49, '1990', '1991'),
        kclPerson('Q770000105', 'Eve Five', 130, '2010', null),
        kclPerson('Q770000107', 'Gia Seven', 50, '1980', '1981'),
    ]]);

    $candidate = kclCandidate();

    // One player gives one clue: the top player is another person.
    expect(kclRankTexts($candidate, 1))->toBe(['Gia Seven played for them from 1980 to 1981'])
        ->and(kclRankTexts($candidate, 8))->toBe([]);
});

it('names no player by a spell longer than 30 years', function (string $end, array $texts) {
    kclSync(['people' => [kclPerson('Q770000107', 'Gia Seven', 50, '1970', $end)]]);

    expect(kclRankTexts(kclCandidate(), 1))->toBe($texts);
})->with([
    '30 years' => ['2000', ['Gia Seven played for them from 1970 to 2000']],
    '31 years' => ['2001', []],
]);

it('names no player by a spell that started before they were born', function () {
    kclSync(['people' => [
        kclPerson('Q770000101', 'Ann One', 60, '2001', '2003'),
        [...kclPerson('Q770000102', 'Bea Two', 70, '1999', '2000'), 'born' => '1980-01-01'],
        [...kclPerson('Q770000103', 'Cat Three', 120, '1984', '2019'), 'born' => '1989-08-14'],
    ]]);

    $candidate = kclCandidate();

    expect(kclRankTexts($candidate, 1))->toBe(['Ann One played for them from 2001 to 2003'])
        ->and(kclRankTexts($candidate, 8))->toBe(['Bea Two played for them from 1999 to 2000']);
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

it('picks among equally sitelinked editions and players the lower QID number, then the earlier year', function () {
    $twice = kclPerson('Q770000101', 'Ann One', 60, '2008', '2009');
    $twice['spells'][] = [...$twice['spells'][0], 'start' => '2002', 'end' => '2003', 'ref' => 'Q770000101$spell-2'];
    kclSync([
        'people' => [$twice, kclPerson('Q770000102', 'Bea Two', 60, '1999', '2000'), kclPerson('Q770000103', 'Cat Three', 60, '1990', '1991')],
        'editions' => [
            kclEdition('Q770000414', '2014-15', 20, KCL_CLUB), kclEdition('Q770000415', '2015-16', 20, KCL_CLUB),
            kclEdition('Q770000416', '2013-14', 20, KCL_CLUB),
        ],
        'openfootball/matches' => [],
    ]);

    $candidate = kclCandidate();

    expect(kclRankTexts($candidate, 1))->toBe(['Ann One played for them from 2002 to 2003'])
        ->and(kclRankTexts($candidate, 8))->toBe(['Bea Two played for them from 1999 to 2000'])
        ->and(kclTexts($candidate, 'honour'))->toBe(['Won the 2014-15 UEFA Champions League', 'Won the 2015-16 UEFA Champions League']);
});

it('makes no clue of an empty column', function () {
    kclSync(['clubs' => [kclClub(KCL_CLUB, 'Testville Athletic', 55, null, null, null), kclClub(KCL_VISITORS, 'Visitors', 10)], 'people' => []]);
    Honour::query()->delete();

    expect(kclCandidate()->clues)->toBe([]);
});

it('returns the clubs at or above the club threshold, by QID number', function () {
    kclSync(['clubs' => [kclClub('Q7700099', 'Small Numbers', 200), kclClub(KCL_CLUB, 'Testville Athletic', 50), kclClub(KCL_VISITORS, 'Visitors', 49)]]);

    expect(array_map(fn (StepCandidate $candidate): string => $candidate->qid, kclCandidates()))->toBe(['Q7700099', KCL_CLUB])
        ->and(kclCandidates(min: 201))->toBe([]);
});
