<?php

use App\Catalogue\EntityWriter;
use App\Content\Generation\Clue;
use App\Content\Generation\StadiumClues;
use App\Content\Generation\StepCandidate;
use App\Enums\Confirmation;
use App\Enums\FactSource;
use App\Enums\Stage;
use App\Models\ClubStadium;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Honour;
use Tests\Fixtures\CatalogueFixture;

// The Step by Step stadium clues, from a synced catalogue of made-up grounds: Grand Bowl (Q990600) with every column
// set and five clubs, Shared Ground (Q990601) without a country but with a city and two clubs of one nation, Split Park
// (Q990602) with clubs of two nations, Bare Ground (Q990607) with neither a country nor a city and one club. Two
// Champions League editions (2009-10 won by Rovers, 2010-11 won by Wanderers) hold the clubs of Grand Bowl.

afterEach(function () {
    CatalogueFixture::cleanup();
});

/** @return array<string, mixed> */
function stcStadium(string $qid, string $name, ?string $nation, ?string $city, ?int $capacity, ?int $opened, int $sitelinks): array
{
    return ['qid' => $qid, 'name' => $name, 'nation' => $nation, 'city' => $city, 'capacity' => $capacity, 'opened_year' => $opened, 'sitelinks' => $sitelinks];
}

/**
 * @param  list<string>  $stadiums
 * @return array<string, mixed>
 */
function stcClub(string $qid, string $name, ?string $nation, ?int $founded, int $sitelinks, array $stadiums): array
{
    return [
        'qid' => $qid, 'name' => $name, 'nation' => $nation, 'city' => null, 'founded_year' => $founded,
        'stadiums' => array_map(fn (string $stadium) => ['stadium' => $stadium, 'from_year' => 1950, 'to_year' => null], $stadiums),
        'sitelinks' => $sitelinks,
    ];
}

/**
 * @param  list<string>  $teams
 * @return array<string, mixed>
 */
function stcEdition(string $qid, string $season, int $sitelinks, array $teams, string $winner): array
{
    return [
        'qid' => $qid, 'competition' => 'Q18756', 'season' => $season, 'start' => null, 'end' => null,
        'winner' => ['team' => $winner, 'ref' => "{$qid}\$winner"],
        'teams' => array_map(fn (string $team) => ['team' => $team, 'ref' => "{$qid}\$team-{$team}"], $teams),
        'ref' => "{$qid}\$edition", 'retrieved' => '2026-12-01', 'sitelinks' => $sitelinks,
    ];
}

function stcSync(): void
{
    $nation = fn (string $qid, string $name, ?string $confederation, int $sitelinks) => [
        'qid' => $qid, 'name' => $name, 'fifa_code' => null, 'confederation' => $confederation, 'sitelinks' => $sitelinks,
    ];
    $lines = [
        'nations' => [
            $nation('Q990100', 'Ruritania', 'UEFA', 120),
            $nation('Q990110', 'Freedonia', null, 90),
            $nation('Q990120', 'Sylvania', 'AFC', 70),
        ],
        'stadiums' => [
            stcStadium('Q990600', 'Grand Bowl', 'Q990100', 'Strelsau', 45362, 1923, 60),
            stcStadium('Q990601', 'Shared Ground', null, 'Syl City', null, 1960, 30),
            stcStadium('Q990602', 'Split Park', null, null, 900, null, 45),
            stcStadium('Q990603', 'Small Field', 'Q990100', 'Zenda', 500, 1950, 29),
            stcStadium('Q990604', 'Freedonia Dome', 'Q990110', null, 700, null, 40),
            // A city stored as a stadium: neither a capacity nor an opened year.
            stcStadium('Q990605', 'Port Town', 'Q990100', 'Port Town', null, null, 300),
            stcStadium('Q990606', 'City Park', null, 'Zenda', 100, null, 35),
            stcStadium('Q990607', 'Bare Ground', null, null, 100, null, 31),
        ],
        'clubs' => [
            stcClub('Q990400', 'Rovers', 'Q990100', 1901, 10, ['Q990600']),
            stcClub('Q990401', 'United', 'Q990100', 1905, 10, ['Q990600']),
            stcClub('Q990402', 'Town', 'Q990100', 1901, 5, ['Q990600']),
            stcClub('Q990403', 'Athletic', 'Q990100', null, 90, ['Q990600']),
            stcClub('Q990404', 'Wanderers', 'Q990100', 1910, 90, ['Q990600']),
            stcClub('Q990410', 'Dynamo', 'Q990120', null, 8, ['Q990601']),
            stcClub('Q990411', 'Spartak', 'Q990120', null, 80, ['Q990601']),
            stcClub('Q990412', 'Corinthians', 'Q990100', null, 3, ['Q990602']),
            stcClub('Q990413', 'Casuals', 'Q990110', null, 4, ['Q990602']),
            stcClub('Q990414', 'Port Town Athletic', 'Q990100', 1920, 50, ['Q990605']),
            stcClub('Q990415', 'Sporting', 'Q990120', null, 2, ['Q990607']),
        ],
        'competitions' => [
            ['qid' => 'Q18756', 'name' => 'UEFA Champions League', 'type' => 'continental', 'nation' => null, 'sitelinks' => 200],
        ],
        'editions' => [
            stcEdition('Q990700', '2009-10', 30, ['Q990400', 'Q990402'], 'Q990400'),
            stcEdition('Q990701', '2010-11', 20, ['Q990401', 'Q990404'], 'Q990404'),
        ],
    ];

    $dir = CatalogueFixture::make(array_map(fn (array $rows) => fn () => $rows, $lines), from: '../empty');
    test()->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])->assertSuccessful();
}

/** @return list<StepCandidate> */
function stcCandidates(int $min = 30, ?int $asOfYear = 2026): array
{
    return app(StadiumClues::class)->candidates(['stadium' => $min], $asOfYear);
}

function stcCandidate(string $qid = 'Q990600', ?int $asOfYear = 2026): StepCandidate
{
    return collect(stcCandidates(asOfYear: $asOfYear))->firstOrFail(fn (StepCandidate $candidate) => $candidate->qid === $qid);
}

/** @return list<array{string, int, string, int, list<string>}> */
function stcRows(string $qid = 'Q990600', ?int $asOfYear = 2026): array
{
    return array_map(fn (Clue $clue) => [$clue->type, $clue->rank, $clue->text, $clue->sitelinks, $clue->tags], stcCandidate($qid, $asOfYear)->clues);
}

/** @return list<string> the texts of one ladder row */
function stcTextsOf(string $type, string $qid = 'Q990600', ?int $asOfYear = 2026): array
{
    return array_values(array_map(
        fn (Clue $clue) => $clue->text,
        array_filter(stcCandidate($qid, $asOfYear)->clues, fn (Clue $clue) => $clue->type === $type),
    ));
}

function stcClue(string $text, string $qid = 'Q990600'): Clue
{
    return collect(stcCandidate($qid)->clues)->firstOrFail(fn (Clue $clue) => $clue->text === $text);
}

function stcId(string $qid): int
{
    return (int) Entity::query()->where('wikidata_qid', $qid)->value('id');
}

/**
 * Rewrites the home stadium rows of a club, through the writer.
 *
 * @param  array<string, mixed>  $change
 */
function stcClubRows(string $club, array $change): void
{
    $rows = ClubStadium::query()->where('club_id', stcId($club))->get()
        ->map(fn (ClubStadium $row) => [...EntityWriter::clubStadiumRow($row), ...$change])->all();
    app(EntityWriter::class)->replaceClubStadiums(stcId($club), $rows);
}

/** Sets the stage a club reached in an edition, which no catalogue source gives, through the catalogue writer. */
function stcStage(string $edition, string $club, ?Stage $stage, ?Confirmation $confirmation = Confirmation::Single): void
{
    $id = stcId($edition);
    $clubId = stcId($club);
    $rows = EditionTeam::query()->where('edition_id', $id)->get()->map(function (EditionTeam $row) use ($clubId, $stage, $confirmation): array {
        $columns = EntityWriter::editionTeamRow($row);

        return $row->team_id === $clubId ? [...$columns, 'stage' => $stage, 'confirmation' => $confirmation] : $columns;
    })->values()->all();

    app(EntityWriter::class)->replaceEditionTeams($id, $rows);
}

/** The stages of the two editions: Town were finalists in 2009-10, United semi-finalists in 2010-11. */
function stcStages(): void
{
    stcStage('Q990700', 'Q990402', Stage::Final);
    stcStage('Q990701', 'Q990401', Stage::SemiFinal);
}

/** Rewrites the confirmation of the winner rows of an edition, through the writer. */
function stcHonourConfirmation(string $edition, Confirmation $confirmation): void
{
    $id = stcId($edition);
    $rows = Honour::query()->where('edition_id', $id)->get()->map(fn (Honour $row) => [...EntityWriter::honourRow($row), 'confirmation' => $confirmation])->all();
    app(EntityWriter::class)->replaceHonours($id, $rows);
}

it('gives every stadium that reaches the threshold, by QID number', function () {
    stcSync();

    expect(array_map(fn (StepCandidate $candidate) => $candidate->qid, stcCandidates()))->toBe(['Q990600', 'Q990601', 'Q990602', 'Q990604', 'Q990606', 'Q990607'])
        ->and(array_map(fn (StepCandidate $candidate) => $candidate->qid, stcCandidates(29)))->toContain('Q990603')
        ->and(array_map(fn (StepCandidate $candidate) => $candidate->qid, stcCandidates(61)))->toBe([]);

    $candidate = stcCandidate();
    expect([$candidate->kind, $candidate->name, $candidate->sitelinks, $candidate->aliases, $candidate->nation, $candidate->tags])
        ->toBe(['stadium', 'Grand Bowl', 60, ['Grand Bowl'], null, []]);
});

// The snapshot holds cities as stadiums, such as Moscow and Amsterdam.
it('makes no answer of a stadium with neither a capacity nor an opened year', function () {
    stcSync();

    expect(Entity::query()->where('wikidata_qid', 'Q990605')->value('sitelinks'))->toBe(300)
        ->and(array_map(fn (StepCandidate $candidate) => $candidate->qid, stcCandidates()))->not->toContain('Q990605');
});

it('words every row of the ladder, with the sitelinks and tags of what a clue names', function () {
    stcSync();
    stcStages();

    expect(stcRows())->toBe([
        // The least known usable edition first: 2010-11 (20 sitelinks) before 2009-10 (30).
        ['club_stage', 1, 'Home of a semi-finalist of the 2010-11 UEFA Champions League', 20, ['Q18756']],
        // 2010-11 is taken, so the winners clue names 2009-10.
        ['club_title', 2, 'Home of the winners of the 2009-10 UEFA Champions League', 30, ['Q18756']],
        // One clue: the fewest sitelinks first, Town's 5.
        ['club_founded', 3, 'Home of a club founded in 1901', 5, ['Q990402']],
        ['in_use', 4, 'A home ground since 1950', 0, []],
        ['opened', 5, 'Opened in 1923', 0, []],
        ['capacity', 6, 'Holds 45,362 spectators', 0, []],
        ['place', 8, 'Located in Strelsau, Ruritania', 120, ['Q990100']],
        // The most sitelinks first, the lower QID number of the two clubs with 90.
        ['club', 9, 'Home of Athletic', 90, ['Q990403']],
    ]);
});

it('gives one clue of each type and no clue that names a person, a confederation or a bare nation or city', function () {
    stcSync();
    stcStages();

    foreach (['Q990600', 'Q990601', 'Q990602', 'Q990604', 'Q990606', 'Q990607'] as $qid) {
        $types = array_map(fn (Clue $clue) => $clue->type, stcCandidate($qid)->clues);

        expect($types)->toBe(array_values(array_unique($types)))->and($types)->not->toContain('confederation', 'nation', 'city');
    }
});

it('gives a stage and a title clue only for editions that ended before the as-of year', function () {
    stcSync();
    stcStages();

    // 2010-11 ends in 2011: with 2011 as the year only 2009-10 is left, and the stage clue takes it.
    expect(stcTextsOf('club_stage', asOfYear: 2011))->toBe(['Home of a finalist of the 2009-10 UEFA Champions League'])
        ->and(stcTextsOf('club_title', asOfYear: 2011))->toBe([])
        ->and(stcTextsOf('club_stage', asOfYear: 2010))->toBe([])
        ->and(stcTextsOf('club_title', asOfYear: 2010))->toBe([])
        ->and(stcTextsOf('club_stage', asOfYear: null))->toBe([])
        ->and(stcTextsOf('club_title', asOfYear: null))->toBe([])
        // The other types need no edition.
        ->and(stcTextsOf('opened', asOfYear: null))->toBe(['Opened in 1923']);
});

it('gives no stage clue without a stage row and none for a club that won the edition', function () {
    stcSync();

    // No catalogue source gives a stage: the synced rows have none.
    expect(stcTextsOf('club_stage'))->toBe([])
        ->and(stcTextsOf('club_title'))->toBe(['Home of the winners of the 2010-11 UEFA Champions League']);

    // Rovers won 2009-10: a stage of the winner is no finalist clue.
    stcStage('Q990700', 'Q990400', Stage::Final);
    expect(stcTextsOf('club_stage'))->toBe([]);

    stcStage('Q990700', 'Q990402', Stage::Group);
    expect(stcTextsOf('club_stage'))->toBe([]);

    stcStage('Q990700', 'Q990402', Stage::Final);
    expect(stcTextsOf('club_stage'))->toBe(['Home of a finalist of the 2009-10 UEFA Champions League']);
});

it('leaves out an edition no home club was at the stadium for', function () {
    stcSync();
    stcStages();

    // United are at the ground from 2012: not in 2010-11. The stage clue is Town's final of 2009-10, the title clue
    // Wanderers' of 2010-11 (Wanderers have no end year and no start year).
    stcClubRows('Q990401', ['from_year' => 2012]);
    expect(stcTextsOf('club_stage'))->toBe(['Home of a finalist of the 2009-10 UEFA Champions League'])
        ->and(stcTextsOf('club_title'))->toBe(['Home of the winners of the 2010-11 UEFA Champions League']);

    // Rovers were at the ground until 2005 only: they cannot be its winners of 2009-10.
    stcClubRows('Q990400', ['from_year' => 1950, 'to_year' => 2005]);
    stcStage('Q990700', 'Q990402', null);
    expect(stcTextsOf('club_stage'))->toBe([])
        ->and(stcTextsOf('club_title'))->toBe(['Home of the winners of the 2010-11 UEFA Champions League']);

    // A tenancy that ends in 2011 still covers 2010-11 (it ends the year the season does).
    stcClubRows('Q990404', ['from_year' => 2000, 'to_year' => 2011]);
    expect(stcTextsOf('club_title'))->toBe(['Home of the winners of the 2010-11 UEFA Champions League']);
    stcClubRows('Q990404', ['from_year' => 2000, 'to_year' => 2010]);
    expect(stcTextsOf('club_title'))->toBe([]);
});

it('uses no stage or winner of a disputed or conflicting row', function () {
    stcSync();
    stcStages();

    // The winner of 2010-11 is disputed: nothing about that edition, who won it or how far a team got, is used.
    stcHonourConfirmation('Q990701', Confirmation::Conflicting);
    expect(stcTextsOf('club_stage'))->toBe(['Home of a finalist of the 2009-10 UEFA Champions League'])
        ->and(stcTextsOf('club_title'))->toBe([]);

    stcHonourConfirmation('Q990701', Confirmation::Single);
    stcStage('Q990700', 'Q990402', Stage::Final, Confirmation::Conflicting);
    expect(stcTextsOf('club_stage'))->toBe(['Home of a semi-finalist of the 2010-11 UEFA Champions League'])
        ->and(stcTextsOf('club_title'))->toBe(['Home of the winners of the 2009-10 UEFA Champions League']);

    stcStage('Q990700', 'Q990402', Stage::Final, Confirmation::Confirmed);
    stcStage('Q990701', 'Q990401', Stage::SemiFinal, Confirmation::Conflicting);
    expect(stcTextsOf('club_stage'))->toBe(['Home of a finalist of the 2009-10 UEFA Champions League']);
});

it('says in which year a club first made the ground a home, while a club still plays there', function () {
    stcSync();

    expect(stcTextsOf('in_use'))->toBe(['A home ground since 1950']);

    stcClubRows('Q990400', ['from_year' => 1923]);
    stcClubRows('Q990401', ['from_year' => 1911, 'confirmation' => Confirmation::Conflicting]);
    expect(stcTextsOf('in_use'))->toBe(['A home ground since 1923'])
        // Rows without a start year give nothing to say.
        ->and(array_column(stcRows('Q990607'), 0))->toContain('in_use');

    ClubStadium::query()->update(['from_year' => null]);
    expect(stcTextsOf('in_use'))->toBe([]);

    // Every row ended: the ground is no home ground any more.
    ClubStadium::query()->update(['from_year' => 1950, 'to_year' => 1999]);
    expect(stcTextsOf('in_use'))->toBe([]);
});

it('names a former home club only when the club has no open row at the ground', function () {
    stcSync();
    expect(stcTextsOf('former_club'))->toBe([]);

    // Rovers left in 1999; Town left and came back (one open row); Athletic and Wanderers left too, Wanderers the better known.
    stcClubRows('Q990400', ['to_year' => 1999]);
    expect(stcTextsOf('former_club'))->toBe(['Former home of Rovers'])
        ->and(stcTextsOf('club'))->toContain('Home of Athletic')->not->toContain('Home of Rovers')
        // A club that left is no home club of the founded-year clue.
        ->and(stcTextsOf('club_founded'))->toBe(['Home of a club founded in 1901']);

    stcClubRows('Q990404', ['to_year' => 2005]);
    stcClubRows('Q990402', ['to_year' => 2005]);
    expect(stcTextsOf('former_club'))->toBe(['Former home of Wanderers'])
        ->and(stcClue('Former home of Wanderers')->tags)->toBe(['Q990404'])
        ->and(stcClue('Former home of Wanderers')->sitelinks)->toBe(90);

    $rows = ClubStadium::query()->where('club_id', stcId('Q990402'))->get()
        ->map(fn (ClubStadium $row) => EntityWriter::clubStadiumRow($row))->all();
    app(EntityWriter::class)->replaceClubStadiums(stcId('Q990402'), [...$rows, [...$rows[0], 'from_year' => 2010, 'to_year' => null]]);
    expect(stcTextsOf('former_club'))->toBe(['Former home of Wanderers']);
});

it('says where the stadium is in one clue', function () {
    stcSync();

    expect(stcTextsOf('place'))->toBe(['Located in Strelsau, Ruritania'])
        // A stored nation and no city.
        ->and(stcTextsOf('place', 'Q990604'))->toBe(['Located in Freedonia'])
        // A city and no nation, none to take from clubs.
        ->and(stcTextsOf('place', 'Q990606'))->toBe(['Located in Zenda'])
        // No stored nation: the one all its clubs share, with the city or without.
        ->and(stcTextsOf('place', 'Q990601'))->toBe(['Located in Syl City, Sylvania'])
        ->and(stcTextsOf('place', 'Q990607'))->toBe(['Located in Sylvania'])
        // Clubs of two nations give none.
        ->and(stcTextsOf('place', 'Q990602'))->toBe([]);
});

it('keeps the place clue to one location, whatever it names', function () {
    stcSync();

    $keys = fn (string $qid) => array_map(fn (Clue $clue) => $clue->keys, array_values(array_filter(stcCandidate($qid)->clues, fn (Clue $clue) => $clue->type === 'place')));

    expect($keys('Q990600'))->toBe([['place', 'entity:Q990100']])
        ->and($keys('Q990606'))->toBe([['place']])
        ->and($keys('Q990607'))->toBe([['place', 'entity:Q990120']]);
});

it('cites the Wikidata pages and catalogue rows the clues are read from', function () {
    stcSync();
    stcStages();

    $column = fn (string $qid, string $property) => ['url' => "https://www.wikidata.org/wiki/$qid", 'note' => "Wikidata $property: $qid"];
    $team = fn (string $edition, string $club) => ['url' => "https://www.wikidata.org/wiki/$edition", 'note' => "Wikidata P1923: {$edition}\$team-{$club}, retrieved 2026-12-01"];

    expect(stcClue('Holds 45,362 spectators')->sources)->toBe([$column('Q990600', 'P1083')])
        ->and(stcClue('Opened in 1923')->sources)->toBe([$column('Q990600', 'P1619')])
        // The edition row is the clue's own source; the home stadium row, which carries no reference here, follows.
        ->and(stcClue('Home of a semi-finalist of the 2010-11 UEFA Champions League')->sources)->toBe([$team('Q990701', 'Q990401'), $column('Q990401', 'P115')])
        ->and(stcClue('Home of the winners of the 2009-10 UEFA Champions League')->sources)->toBe([
            ['url' => 'https://www.wikidata.org/wiki/Q990700', 'note' => 'Wikidata P1346: Q990700$winner, retrieved 2026-12-01'],
            $column('Q990400', 'P115'),
        ])
        ->and(stcClue('Home of a club founded in 1901')->sources)->toBe([$column('Q990402', 'P571'), $column('Q990402', 'P115')])
        // The home stadium rows carry no reference: the club's page is where P115 says it.
        ->and(stcClue('A home ground since 1950')->sources)->toBe([$column('Q990400', 'P115')])
        ->and(stcClue('Located in Strelsau, Ruritania')->sources)->toBe([$column('Q990600', 'P131, P17')])
        ->and(stcClue('Located in Zenda', 'Q990606')->sources)->toBe([$column('Q990606', 'P131')])
        ->and(stcClue('Home of Athletic')->sources)->toBe([$column('Q990403', 'P115')]);
});

it('cites the clubs\' page for a nation and a city taken from the clubs', function () {
    stcSync();

    expect(stcClue('Located in Sylvania', 'Q990607')->sources)->toBe([
        ['url' => 'https://www.wikidata.org/wiki/Q990415', 'note' => 'Wikidata P115: Q990415'],
        ['url' => 'https://www.wikidata.org/wiki/Q990415', 'note' => 'Wikidata P159, P131, P17: Q990415'],
    ])
        ->and(stcClue('Located in Syl City, Sylvania', 'Q990601')->sources)->toBe([
            ['url' => 'https://www.wikidata.org/wiki/Q990601', 'note' => 'Wikidata P131: Q990601'],
            ['url' => 'https://www.wikidata.org/wiki/Q990410', 'note' => 'Wikidata P115: Q990410'],
            ['url' => 'https://www.wikidata.org/wiki/Q990410', 'note' => 'Wikidata P159, P131, P17: Q990410'],
        ]);
});

it('takes the grounds of the other stadiums as the ladder says', function () {
    stcSync();

    expect(stcRows('Q990601'))->toBe([
        ['in_use', 4, 'A home ground since 1950', 0, []],
        ['opened', 5, 'Opened in 1960', 0, []],
        ['place', 8, 'Located in Syl City, Sylvania', 70, ['Q990120']],
        ['club', 9, 'Home of Spartak', 80, ['Q990411']],
    ])
        ->and(array_column(stcRows('Q990602'), 2))->toBe(['A home ground since 1950', 'Holds 900 spectators', 'Home of Casuals'])
        // A stored country without a confederation, no club.
        ->and(array_column(stcRows('Q990604'), 2))->toBe(['Holds 700 spectators', 'Located in Freedonia'])
        ->and(array_column(stcRows('Q990606'), 2))->toBe(['Holds 100 spectators', 'Located in Zenda']);
});

it('uses single, confirmed and unmarked home stadium rows and no conflicting one', function () {
    stcSync();
    expect(ClubStadium::query()->whereNotNull('confirmation')->count())->toBe(0)
        ->and(stcTextsOf('club'))->toBe(['Home of Athletic']);

    stcClubRows('Q990403', ['confirmation' => Confirmation::Single]);
    stcClubRows('Q990404', ['confirmation' => Confirmation::Confirmed]);
    expect(stcTextsOf('club'))->toBe(['Home of Athletic']);

    stcClubRows('Q990403', ['confirmation' => Confirmation::Conflicting]);
    stcClubRows('Q990402', ['confirmation' => Confirmation::Conflicting]);
    expect(stcTextsOf('club'))->toBe(['Home of Wanderers'])
        // Town's 1901 is gone: Rovers share it and tie with United on sitelinks, with the lower QID number.
        ->and(stcTextsOf('club_founded'))->toBe(['Home of a club founded in 1901'])
        ->and(stcClue('Home of a club founded in 1901')->tags)->toBe(['Q990400']);
});

it('cites both sources of a home stadium row that has them', function () {
    stcSync();
    $sha = str_repeat('b', 40);
    stcClubRows('Q990403', [
        'source' => FactSource::Wikidata, 'source_ref' => 'q990403$ground', 'retrieved_at' => '2026-12-01',
        'second_source' => FactSource::Openfootball, 'second_source_ref' => "openfootball/clubs@$sha:grounds.txt#L4", 'second_retrieved_at' => '2026-12-02',
        'confirmation' => Confirmation::Confirmed,
    ]);

    expect(stcClue('Home of Athletic')->sources)->toBe([
        ['url' => 'https://www.wikidata.org/wiki/Q990403', 'note' => 'Wikidata P115: q990403$ground, retrieved 2026-12-01'],
        ['url' => "https://github.com/openfootball/clubs/blob/$sha/grounds.txt#L4", 'note' => "openfootball home stadium: openfootball/clubs@$sha:grounds.txt#L4, retrieved 2026-12-02"],
    ]);
});

// The fact is what a clue states about the catalogue: Step by Step never holds the same fact twice.
it('names the catalogue fact of every clue', function () {
    stcSync();
    stcStages();

    expect(array_map(fn (Clue $clue) => [$clue->type, $clue->fact], stcCandidate()->clues))->toBe([
        ['club_stage', 'club_stage:Q990701'],
        ['club_title', 'club_title:Q990700'],
        ['club_founded', 'club_founded:Q990402'],
        ['in_use', 'in_use'],
        ['opened', 'opened'],
        ['capacity', 'capacity'],
        ['place', 'place'],
        ['club', 'club:Q990403'],
    ]);
});

it('gives each clue a fact no other clue of the stadium has', function () {
    stcSync();
    stcStages();

    foreach (['Q990600', 'Q990601', 'Q990602', 'Q990604', 'Q990606', 'Q990607'] as $qid) {
        $facts = array_map(fn (Clue $clue) => $clue->fact, stcCandidate($qid)->clues);
        expect($facts)->each->not->toBe('')->and($facts)->toBe(array_values(array_unique($facts)));
    }
});

// What a clue names is its keys, and what it is true of its match: the assembler refuses a repeat and counts a first clue.
it('names the keys and the first clue predicate of every clue', function () {
    stcSync();
    stcStages();

    expect(array_map(fn (Clue $clue) => [$clue->type, $clue->keys, $clue->match], stcCandidate()->clues))->toBe([
        ['club_stage', ['edition:Q990701'], ['rule' => 'club_stage', 'edition' => 'Q990701', 'stage' => 'semi_final']],
        ['club_title', ['edition:Q990700'], ['rule' => 'club_title', 'edition' => 'Q990700']],
        ['club_founded', [], ['rule' => 'club_founded', 'year' => 1901]],
        ['in_use', [], ['rule' => 'in_use', 'year' => 1950]],
        ['opened', [], ['rule' => 'opened', 'year' => 1923]],
        // A bare type: never a first clue.
        ['capacity', [], null],
        ['place', ['place', 'entity:Q990100'], ['rule' => 'place', 'city' => 'Strelsau', 'nation' => 'Q990100']],
        // A clue that names a club carries no predicate: it is never a first clue.
        ['club', ['entity:Q990403'], null],
    ]);

    expect(stcClue('Located in Syl City, Sylvania', 'Q990601')->match)->toBe(['rule' => 'place', 'city' => 'Syl City'])
        ->and(stcClue('Located in Zenda', 'Q990606')->match)->toBe(['rule' => 'place', 'city' => 'Zenda'])
        // Without a city no predicate counts the clue.
        ->and(stcClue('Located in Freedonia', 'Q990604')->match)->toBeNull()
        ->and(stcClue('Located in Sylvania', 'Q990607')->match)->toBeNull();

    stcClubRows('Q990400', ['to_year' => 1999]);
    expect(stcClue('Former home of Rovers')->keys)->toBe(['entity:Q990400'])
        ->and(stcClue('Former home of Rovers')->match)->toBeNull();
});

it('rates a stadium by the lower of its own sitelinks and its best known home club', function () {
    stcSync();
    config(['content.step_by_step.stadium.rate_by_home_club' => true]);

    expect(stcCandidate('Q990600')->sitelinks)->toBe(60)
        // Own 60, best home club 90: the own count.
        ->and(stcCandidate('Q990600')->rating)->toBe(60)
        // Own 30, best home club Spartak 80: the own count.
        ->and(stcCandidate('Q990601')->rating)->toBe(30)
        // Own 45, best home club Casuals 4: the club's count.
        ->and(stcCandidate('Q990602')->sitelinks)->toBe(45)
        ->and(stcCandidate('Q990602')->rating)->toBe(4);
});

it('rates a stadium without a home club by its own sitelinks', function () {
    stcSync();
    config(['content.step_by_step.stadium.rate_by_home_club' => true]);

    expect(stcCandidate('Q990604')->rating)->toBe(40);
});

it('leaves a conflicting home stadium row out of the rating', function () {
    stcSync();
    config(['content.step_by_step.stadium.rate_by_home_club' => true]);

    // Casuals (4) is the best of Split Park's two clubs once Corinthians (3) is disputed.
    stcClubRows('Q990412', ['confirmation' => Confirmation::Conflicting]);
    expect(stcCandidate('Q990602')->rating)->toBe(4);

    stcClubRows('Q990413', ['confirmation' => Confirmation::Conflicting]);
    expect(stcCandidate('Q990602')->rating)->toBe(45);
});

it('rates a stadium by its own sitelinks when rate_by_home_club is off', function () {
    stcSync();
    config(['content.step_by_step.stadium.rate_by_home_club' => false]);

    expect(stcCandidate('Q990602')->rating)->toBe(45)
        ->and(stcCandidate('Q990600')->rating)->toBe(60);
});
