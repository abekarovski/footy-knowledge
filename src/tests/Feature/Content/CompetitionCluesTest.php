<?php

use App\Catalogue\EntityWriter;
use App\Content\Generation\Clue;
use App\Content\Generation\CompetitionClues;
use App\Content\Generation\Sitelinks;
use App\Content\Generation\StepCandidate;
use App\Enums\Confirmation;
use App\Enums\Stage;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Honour;
use Tests\Fixtures\CatalogueFixture;

// The Step by Step competition clues, from a synced catalogue of made-up competitions: a Ruritanian league (Q990700)
// with nine seasons, a Sylvanian cup that only Ruritanian clubs won (Q990701), an award (Q990702), a Ruritanian
// league with winners from two nations (Q990704), a cup without a nation (Q990705), and the real World Cup and
// Champions League. The sync stores no edition stage, so the finalists are written through EntityWriter.

afterEach(function () {
    CatalogueFixture::cleanup();
});

/** @return array<string, mixed> */
function cpcCompetition(string $qid, string $name, string $type, int $sitelinks, ?string $nation = null): array
{
    return ['qid' => $qid, 'name' => $name, 'type' => $type, 'nation' => $nation, 'sitelinks' => $sitelinks];
}

/** @return array<string, mixed> */
function cpcClub(string $qid, string $name, ?string $nation, int $sitelinks): array
{
    return ['qid' => $qid, 'name' => $name, 'nation' => $nation, 'city' => null, 'founded_year' => null, 'stadiums' => [], 'sitelinks' => $sitelinks];
}

/**
 * @param  list<string>  $others  the teams of the edition besides the winner
 * @return array<string, mixed>
 */
function cpcEdition(string $qid, string $competition, string $season, ?string $winner, array $others = []): array
{
    $teams = $winner === null ? $others : [$winner, ...$others];
    sort($teams);

    return [
        'qid' => $qid, 'competition' => $competition, 'season' => $season, 'start' => null, 'end' => null,
        'winner' => $winner === null ? null : ['team' => $winner, 'ref' => "{$qid}\$winner"],
        'teams' => array_map(fn (string $team) => ['team' => $team, 'ref' => "{$qid}\$team-{$team}"], $teams),
        'ref' => "{$qid}\$edition", 'retrieved' => '2026-12-01', 'sitelinks' => 5,
    ];
}

function cpcId(string $qid): int
{
    return (int) Entity::query()->where('wikidata_qid', $qid)->value('id');
}

/**
 * Rewrites the rows of some teams of an edition, through the writer.
 *
 * @param  list<string>  $teams
 * @param  array<string, mixed>  $change
 */
function cpcTeamRows(string $edition, array $teams, array $change): void
{
    $ids = array_map(cpcId(...), $teams);
    $rows = EditionTeam::query()->where('edition_id', cpcId($edition))->get()
        ->map(fn (EditionTeam $team) => [...EntityWriter::editionTeamRow($team), ...(in_array($team->team_id, $ids, true) ? $change : [])])->all();
    app(EntityWriter::class)->replaceEditionTeams(cpcId($edition), $rows);
}

function cpcHonourConfirmation(string $edition, ?Confirmation $confirmation): void
{
    $rows = Honour::query()->where('edition_id', cpcId($edition))->get()
        ->map(fn (Honour $honour) => [...EntityWriter::honourRow($honour), 'confirmation' => $confirmation])->all();
    app(EntityWriter::class)->replaceHonours(cpcId($edition), $rows);
}

function cpcSync(): void
{
    $nation = fn (string $qid, string $name, int $sitelinks) => [
        'qid' => $qid, 'name' => $name, 'fifa_code' => null, 'confederation' => 'UEFA', 'sitelinks' => $sitelinks,
    ];
    $team = fn (string $qid, string $name, string $of, int $sitelinks) => [
        'qid' => $qid, 'name' => $name, 'nation' => $of, 'gender' => 'men', 'sitelinks' => $sitelinks,
    ];
    $league = 'Q990700';
    $lines = [
        'nations' => [$nation('Q990100', 'Ruritania', 120), $nation('Q990120', 'Sylvania', 70)],
        'clubs' => [
            cpcClub('Q990400', 'Rovers', 'Q990100', 70),
            cpcClub('Q990401', 'Athletic', 'Q990100', 60),
            cpcClub('Q990402', 'City', 'Q990100', 10),
            cpcClub('Q990403', 'Brigadiers', 'Q990100', 10),
            cpcClub('Q990404', 'Dynamo', 'Q990100', 20),
            cpcClub('Q990405', 'Spartak', 'Q990100', 30),
            cpcClub('Q990406', 'Town', 'Q990100', 40),
            cpcClub('Q990407', 'United', 'Q990100', 100),
            cpcClub('Q990410', 'Corinthians', 'Q990120', 50),
            cpcClub('Q990411', 'Nomads', null, 50),
        ],
        'national_teams' => [
            $team('Q990200', 'Ruritania national football team', 'Q990100', 90),
            $team('Q990220', 'Sylvania national football team', 'Q990120', 60),
        ],
        'competitions' => [
            cpcCompetition('Q18756', 'UEFA Champions League', 'continental', 150),
            cpcCompetition('Q19317', 'FIFA World Cup', 'international', 200),
            cpcCompetition($league, 'Ruritanian League', 'league', 80, 'Q990100'),
            cpcCompetition('Q990701', 'Friendship Cup', 'cup', 90, 'Q990120'),
            cpcCompetition('Q990702', 'Golden Boot', 'award', 90, 'Q990100'),
            cpcCompetition('Q990703', 'Zenda Shield', 'cup', 79),
            cpcCompetition('Q990704', 'Border League', 'league', 90, 'Q990100'),
            cpcCompetition('Q990705', 'Nomad Cup', 'cup', 90),
        ],
        'editions' => [
            cpcEdition('Q990500', $league, '1990-91', 'Q990400', ['Q990401']),
            cpcEdition('Q990501', $league, '1991-92', 'Q990401'),
            cpcEdition('Q990502', $league, '1992-93', 'Q990400', ['Q990401']),
            cpcEdition('Q990503', $league, '1993-94', 'Q990402', ['Q990403']),
            cpcEdition('Q990504', $league, '1994-95', 'Q990403'),
            cpcEdition('Q990505', $league, '1995-96', 'Q990404'),
            cpcEdition('Q990506', $league, '1996-97', 'Q990405'),
            cpcEdition('Q990507', $league, '1997-98', 'Q990406'),
            cpcEdition('Q990508', $league, '1998-99', 'Q990407'),
            // A final whose winner nobody gives.
            cpcEdition('Q990509', $league, '1999-00', null, ['Q990407']),
            cpcEdition('Q990510', 'Q19317', '1990', 'Q990200', ['Q990220']),
            cpcEdition('Q990520', 'Q18756', '1990-91', 'Q990400'),
            cpcEdition('Q990530', 'Q990701', '1990-91', 'Q990401'),
            cpcEdition('Q990531', 'Q990701', '1991-92', 'Q990400'),
            cpcEdition('Q990540', 'Q990702', '1990-91', 'Q990400'),
            cpcEdition('Q990550', 'Q990704', '1990-91', 'Q990400'),
            cpcEdition('Q990551', 'Q990704', '1991-92', 'Q990410'),
            cpcEdition('Q990560', 'Q990705', '1990-91', 'Q990400'),
            cpcEdition('Q990561', 'Q990705', '1991-92', 'Q990411'),
        ],
    ];

    $dir = CatalogueFixture::counted(array_map(fn (array $rows) => fn () => $rows, $lines), from: '../empty');
    config(['content.catalogue_path' => $dir]);
    test()->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])->assertSuccessful();

    $final = ['stage' => Stage::Final];
    cpcTeamRows('Q990500', ['Q990400', 'Q990401'], $final);
    cpcTeamRows('Q990502', ['Q990400', 'Q990401'], $final);
    cpcTeamRows('Q990503', ['Q990402', 'Q990403'], $final);
    cpcTeamRows('Q990509', ['Q990407'], $final);
    cpcTeamRows('Q990510', ['Q990200', 'Q990220'], $final);
}

/** @return list<StepCandidate> */
function cpcCandidates(?int $asOfYear = 2026, int $min = 80): array
{
    return app(CompetitionClues::class)->candidates(['competition' => $min], $asOfYear, Sitelinks::read((string) config('content.catalogue_path')));
}

function cpcCandidate(string $qid = 'Q990700', ?int $asOfYear = 2026): StepCandidate
{
    return collect(cpcCandidates($asOfYear))->firstOrFail(fn (StepCandidate $candidate) => $candidate->qid === $qid);
}

/** @return list<string> */
function cpcTexts(string $qid = 'Q990700', ?int $asOfYear = 2026): array
{
    return array_map(fn (Clue $clue) => $clue->text, cpcCandidate($qid, $asOfYear)->clues);
}

function cpcClue(string $text, string $qid = 'Q990700'): Clue
{
    return collect(cpcCandidate($qid)->clues)->firstOrFail(fn (Clue $clue) => $clue->text === $text);
}

it('gives every competition that reaches the threshold, by QID number', function () {
    cpcSync();

    expect(array_map(fn (StepCandidate $candidate) => $candidate->qid, cpcCandidates()))
        ->toBe(['Q18756', 'Q19317', 'Q990700', 'Q990701', 'Q990702', 'Q990704', 'Q990705'])
        ->and(array_map(fn (StepCandidate $candidate) => $candidate->qid, cpcCandidates(min: 79)))->toContain('Q990703');

    $candidate = cpcCandidate();
    expect([$candidate->kind, $candidate->name, $candidate->sitelinks, $candidate->aliases, $candidate->nation, $candidate->tags])
        ->toBe(['competition', 'Ruritanian League', 80, ['Ruritanian League'], null, []]);
});

it('words every row of the ladder, with the sitelinks and tags of what a clue names', function () {
    cpcSync();

    expect(array_map(fn (Clue $clue) => [$clue->type, $clue->rank, $clue->text, $clue->sitelinks, $clue->tags], cpcCandidate()->clues))->toBe([
        // The fewest sitelinks first; Athletic lost two finals, the earlier one counts. Neither winner is a runner-up,
        // and the 1999-00 final has no known winner.
        ['runners_up', 1, 'Brigadiers were runners-up in 1993-94', 10, ['Q990403']],
        ['runners_up', 1, 'Athletic were runners-up in 1990-91', 60, ['Q990401']],
        // Four winners beside two runners-up; City and Brigadiers tie on sitelinks, the lower QID number first.
        ['winners', 2, 'Won by City in 1993-94', 10, ['Q990402']],
        ['winners', 2, 'Won by Brigadiers in 1994-95', 10, ['Q990403']],
        ['winners', 2, 'Won by Dynamo in 1995-96', 20, ['Q990404']],
        ['winners', 2, 'Won by Spartak in 1996-97', 30, ['Q990405']],
        ['type', 3, 'Contested by clubs from Ruritania', 120, ['Q990100']],
    ]);
});

it('gives up to six winners, each team with its first win, when there is no runner-up', function () {
    cpcSync();
    foreach (['Q990500', 'Q990502', 'Q990503'] as $edition) {
        cpcTeamRows($edition, ['Q990400', 'Q990401', 'Q990402', 'Q990403'], ['stage' => null]);
    }

    expect(cpcTexts())->toBe([
        'Won by City in 1993-94', 'Won by Brigadiers in 1994-95', 'Won by Dynamo in 1995-96', 'Won by Spartak in 1996-97',
        'Won by Town in 1997-98', 'Won by Athletic in 1991-92', 'Contested by clubs from Ruritania',
    ]);
});

it('names a national team by its nation and tags both', function () {
    cpcSync();

    expect(array_map(fn (Clue $clue) => [$clue->text, $clue->sitelinks, $clue->tags], cpcCandidate('Q19317')->clues))->toBe([
        ['Sylvania were runners-up in 1990', 60, ['Q990220', 'Q990120']],
        ['Won by Ruritania in 1990', 90, ['Q990200', 'Q990100']],
        ['Contested by national teams', 0, []],
    ]);
});

it('says what kind of competition it is, with the nation of a league or cup', function () {
    cpcSync();

    expect(cpcTexts('Q18756'))->toBe(['Won by Rovers in 1990-91', 'Contested by clubs from across a continent'])
        // The competition's own nation, whatever the nations of its winners.
        ->and(cpcTexts('Q990701'))->toBe(['Won by Athletic in 1990-91', 'Won by Rovers in 1991-92', 'A knockout competition for clubs from Sylvania'])
        ->and(cpcClue('A knockout competition for clubs from Sylvania', 'Q990701')->tags)->toBe(['Q990120'])
        ->and(cpcTexts('Q990702'))->toBe(['Won by Rovers in 1990-91'])
        ->and(cpcTexts('Q990704'))->toBe(['Won by Corinthians in 1991-92', 'Won by Rovers in 1990-91', 'Contested by clubs from Ruritania'])
        ->and(cpcTexts('Q990705'))->toBe(['Won by Nomads in 1991-92', 'Won by Rovers in 1990-91']);
});

it('cites the rows and the Wikidata pages the clues stand on', function () {
    cpcSync();

    $item = fn (string $qid) => "https://www.wikidata.org/wiki/$qid";
    $row = fn (string $subject, string $property, string $ref) => [['url' => $item($subject), 'note' => "Wikidata $property: $subject\$$ref, retrieved 2026-12-01"]];
    $column = fn (string $qid, string $what) => ['url' => $item($qid), 'note' => "Wikidata $what: $qid"];

    expect(cpcClue('Brigadiers were runners-up in 1993-94')->sources)->toBe($row('Q990503', 'P1923', 'team-Q990403'))
        ->and(cpcClue('Won by City in 1993-94')->sources)->toBe($row('Q990503', 'P1346', 'winner'))
        ->and(cpcClue('Contested by clubs from Ruritania')->sources)
        ->toBe([$column('Q990700', 'competition type and nation')])
        ->and(cpcClue('Contested by national teams', 'Q19317')->sources)->toBe([$column('Q19317', 'competition type')]);
});

it('uses single, confirmed and unmarked winners and nothing of an edition with a conflicting one', function () {
    cpcSync();

    foreach ([null, Confirmation::Confirmed, Confirmation::Single] as $confirmation) {
        cpcHonourConfirmation('Q990503', $confirmation);
        expect(cpcTexts())->toContain('Won by City in 1993-94', 'Brigadiers were runners-up in 1993-94');
    }

    cpcHonourConfirmation('Q990503', Confirmation::Conflicting);

    expect(cpcTexts())->toBe([
        'Athletic were runners-up in 1990-91', 'Athletic were runners-up in 1992-93',
        'Won by Brigadiers in 1994-95', 'Won by Dynamo in 1995-96', 'Won by Spartak in 1996-97', 'Won by Town in 1997-98',
        'Contested by clubs from Ruritania',
    ]);
});

it('gives no runner-up from an edition with a conflicting finalist row', function () {
    cpcSync();
    cpcTeamRows('Q990503', ['Q990402'], ['confirmation' => Confirmation::Conflicting]);

    expect(array_values(array_filter(cpcTexts(), fn (string $text) => str_contains($text, 'runners-up'))))
        ->toBe(['Athletic were runners-up in 1990-91', 'Athletic were runners-up in 1992-93'])
        ->and(cpcTexts())->toContain('Won by City in 1993-94');
});

it('takes only editions that ended before the as-of year', function () {
    cpcSync();

    expect(cpcTexts(asOfYear: 1993))->toBe([
        'Athletic were runners-up in 1990-91', 'Won by Athletic in 1991-92', 'Won by Rovers in 1990-91', 'Contested by clubs from Ruritania',
    ])
        ->and(cpcTexts(asOfYear: null))->toBe(['Contested by clubs from Ruritania'])
        ->and(cpcTexts('Q19317', null))->toBe(['Contested by national teams']);
});
