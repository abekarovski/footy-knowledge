<?php

use App\Catalogue\EntityWriter;
use App\Content\Generation\Clue;
use App\Content\Generation\StadiumClues;
use App\Content\Generation\StepCandidate;
use App\Enums\Confirmation;
use App\Enums\FactSource;
use App\Models\ClubStadium;
use App\Models\Entity;
use Tests\Fixtures\CatalogueFixture;

// The Step by Step stadium clues, from a synced catalogue of made-up grounds: Grand Bowl (Q990600) with every column
// set and five clubs, Shared Ground (Q990601) without a country but with two clubs of one nation, Split Park
// (Q990602) with clubs of two nations.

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
            stcStadium('Q990601', 'Shared Ground', null, null, null, 1960, 30),
            stcStadium('Q990602', 'Split Park', null, null, 900, null, 45),
            stcStadium('Q990603', 'Small Field', 'Q990100', 'Zenda', 500, 1950, 29),
            stcStadium('Q990604', 'Freedonia Dome', 'Q990110', null, 700, null, 40),
            // A city stored as a stadium: neither a capacity nor an opened year.
            stcStadium('Q990605', 'Port Town', 'Q990100', 'Port Town', null, null, 300),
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
        ],
    ];

    $dir = CatalogueFixture::make(array_map(fn (array $rows) => fn () => $rows, $lines), from: '../empty');
    test()->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])->assertSuccessful();
}

/** @return list<StepCandidate> */
function stcCandidates(int $min = 30): array
{
    return app(StadiumClues::class)->candidates(['stadium' => $min], 2026);
}

function stcCandidate(string $qid = 'Q990600'): StepCandidate
{
    return collect(stcCandidates())->firstOrFail(fn (StepCandidate $candidate) => $candidate->qid === $qid);
}

/** @return list<array{string, int, string, int, list<string>}> */
function stcRows(string $qid = 'Q990600'): array
{
    return array_map(fn (Clue $clue) => [$clue->type, $clue->rank, $clue->text, $clue->sitelinks, $clue->tags], stcCandidate($qid)->clues);
}

/** @return list<string> the texts of one ladder row */
function stcTextsOf(string $type, string $qid = 'Q990600'): array
{
    return array_values(array_map(
        fn (Clue $clue) => $clue->text,
        array_filter(stcCandidate($qid)->clues, fn (Clue $clue) => $clue->type === $type),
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

it('gives every stadium that reaches the threshold, by QID number', function () {
    stcSync();

    expect(array_map(fn (StepCandidate $candidate) => $candidate->qid, stcCandidates()))->toBe(['Q990600', 'Q990601', 'Q990602', 'Q990604'])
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

    expect(stcRows())->toBe([
        ['capacity', 1, 'Holds 45,362 spectators', 0, []],
        ['opened', 2, 'Opened in 1923', 0, []],
        // The fewest sitelinks first; Rovers share Town's year, so the next other year is United's.
        ['club_founded', 3, 'Home of a club founded in 1901', 5, ['Q990402']],
        ['club_founded', 3, 'Home of a club founded in 1905', 10, ['Q990401']],
        ['confederation', 4, 'Located in a UEFA country', 0, []],
        ['nation', 5, 'Located in Ruritania', 120, ['Q990100']],
        ['city', 6, 'Located in Strelsau', 0, []],
        // The most sitelinks first, the lower QID number of the two clubs with 90.
        ['club', 7, 'Home of Athletic', 90, ['Q990403']],
        ['club', 7, 'Home of Wanderers', 90, ['Q990404']],
    ]);
});

it('cites the Wikidata pages the clues are read from', function () {
    stcSync();

    $column = fn (string $qid, string $property) => ['url' => "https://www.wikidata.org/wiki/$qid", 'note' => "Wikidata $property: $qid"];

    expect(stcClue('Holds 45,362 spectators')->sources)->toBe([$column('Q990600', 'P1083')])
        ->and(stcClue('Opened in 1923')->sources)->toBe([$column('Q990600', 'P1619')])
        // The home stadium rows carry no reference: the club's page is where P115 says it.
        ->and(stcClue('Home of a club founded in 1901')->sources)->toBe([$column('Q990402', 'P115'), $column('Q990402', 'P571')])
        ->and(stcClue('Located in a UEFA country')->sources)->toBe([$column('Q990600', 'P131, P17'), $column('Q990100', 'P463')])
        ->and(stcClue('Located in Ruritania')->sources)->toBe([$column('Q990600', 'P131, P17')])
        ->and(stcClue('Located in Strelsau')->sources)->toBe([$column('Q990600', 'P131')])
        ->and(stcClue('Home of Athletic')->sources)->toBe([$column('Q990403', 'P115')]);
});

it('takes the nation all clubs share when the stadium has no country, and none when they differ', function () {
    stcSync();

    expect(stcRows('Q990601'))->toBe([
        ['opened', 2, 'Opened in 1960', 0, []],
        ['confederation', 4, 'Located in an AFC country', 0, []],
        ['nation', 5, 'Located in Sylvania', 70, ['Q990120']],
        ['club', 7, 'Home of Spartak', 80, ['Q990411']],
        ['club', 7, 'Home of Dynamo', 8, ['Q990410']],
    ])
        ->and(stcClue('Located in Sylvania', 'Q990601')->sources)->toBe([
            ['url' => 'https://www.wikidata.org/wiki/Q990410', 'note' => 'Wikidata P115: Q990410'],
            ['url' => 'https://www.wikidata.org/wiki/Q990410', 'note' => 'Wikidata P159, P131, P17: Q990410'],
        ])
        ->and(array_column(stcRows('Q990602'), 2))->toBe(['Holds 900 spectators', 'Home of Casuals', 'Home of Corinthians'])
        // A stored country without a confederation.
        ->and(array_column(stcRows('Q990604'), 2))->toBe(['Holds 700 spectators', 'Located in Freedonia']);
});

it('uses single, confirmed and unmarked home stadium rows and no conflicting one', function () {
    stcSync();
    expect(ClubStadium::query()->whereNotNull('confirmation')->count())->toBe(0)
        ->and(stcTextsOf('club'))->toBe(['Home of Athletic', 'Home of Wanderers']);

    stcClubRows('Q990403', ['confirmation' => Confirmation::Single]);
    stcClubRows('Q990404', ['confirmation' => Confirmation::Confirmed]);
    expect(stcTextsOf('club'))->toBe(['Home of Athletic', 'Home of Wanderers']);

    stcClubRows('Q990403', ['confirmation' => Confirmation::Conflicting]);
    stcClubRows('Q990402', ['confirmation' => Confirmation::Conflicting]);
    expect(stcTextsOf('club'))->toBe(['Home of Wanderers', 'Home of Rovers'])
        ->and(stcTextsOf('club_founded'))->toBe(['Home of a club founded in 1901', 'Home of a club founded in 1905'])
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

    expect(array_map(fn (Clue $clue) => [$clue->type, $clue->fact], stcCandidate()->clues))->toBe([
        ['capacity', 'capacity'],
        ['opened', 'opened'],
        ['club_founded', 'club_founded:Q990402'],
        ['club_founded', 'club_founded:Q990401'],
        ['confederation', 'confederation'],
        ['nation', 'nation:Q990100'],
        ['city', 'city'],
        ['club', 'club:Q990403'],
        ['club', 'club:Q990404'],
    ])
        // The nation of a stadium without a country is the one its clubs share.
        ->and(array_column(array_map(fn (Clue $clue) => ['fact' => $clue->fact], stcCandidate('Q990601')->clues), 'fact'))
        ->toBe(['opened', 'confederation', 'nation:Q990120', 'club:Q990411', 'club:Q990410']);
});

it('gives each clue a fact no other clue of the stadium has', function () {
    stcSync();

    foreach (['Q990600', 'Q990601', 'Q990602', 'Q990604'] as $qid) {
        $facts = array_map(fn (Clue $clue) => $clue->fact, stcCandidate($qid)->clues);
        expect($facts)->each->not->toBe('')->and($facts)->toBe(array_values(array_unique($facts)));
    }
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
