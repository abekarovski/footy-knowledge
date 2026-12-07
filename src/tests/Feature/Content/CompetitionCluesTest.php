<?php

use App\Catalogue\EntityWriter;
use App\Content\Generation\Clue;
use App\Content\Generation\CompetitionClues;
use App\Content\Generation\StepCandidate;
use App\Enums\Confirmation;
use App\Enums\FactSource;
use App\Enums\Stage;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\FootballMatch;
use App\Models\Goal;
use App\Models\Honour;
use Tests\Fixtures\CatalogueFixture;

// The Step by Step competition clues, from a synced catalogue of made-up competitions: a Ruritanian league (Q990700)
// with nine seasons, a Sylvanian cup that only Ruritanian clubs won (Q990701), an award (Q990702), a Ruritanian
// league with winners from two nations (Q990704), a cup without a nation (Q990705), and the real World Cup and
// Champions League. The sync stores no edition stage, host, points, match or goal of a made-up edition, so those are
// written through EntityWriter or the models.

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

/**
 * A match of an edition, as openfootball has it. The ref names the pair, so each match has its own.
 *
 * @return array<string, mixed>
 */
function cpcMatchRow(string $edition, string $home, string $away, int $homeScore, int $awayScore, string $day, Confirmation $confirmation = Confirmation::Confirmed, ?string $round = null): array
{
    $team = fn (string $qid) => Entity::query()->where('wikidata_qid', $qid)->firstOrFail();

    return [
        'edition_id' => cpcId($edition), 'round' => $round, 'played_on' => $day,
        'home_team_id' => $team($home)->id, 'home_team_kind' => $team($home)->kind,
        'away_team_id' => $team($away)->id, 'away_team_kind' => $team($away)->kind,
        'home_score' => $homeScore, 'away_score' => $awayScore,
        'source' => FactSource::Openfootball, 'source_ref' => "openfootball/football.json@abc123:$edition/$home-$away.json#/matches/0",
        'retrieved_at' => '2026-12-01', 'confirmation' => $confirmation,
    ];
}

function cpcMatchId(string $edition, string $home, string $away): int
{
    return (int) FootballMatch::query()->where('edition_id', cpcId($edition))->where('home_team_id', cpcId($home))
        ->where('away_team_id', cpcId($away))->value('id');
}

/**
 * A goal of a club in a match, with a reference of its own.
 *
 * @return array<string, mixed>
 */
function cpcGoal(string $team, string $person, int $n, bool $own = false, Confirmation $confirmation = Confirmation::Confirmed, string $ref = ''): array
{
    return [
        'team_id' => cpcId($team), 'team_kind' => Entity::query()->where('wikidata_qid', $team)->firstOrFail()->kind, 'person_id' => cpcId($person),
        'scorer_name' => 'Scorer', 'own_goal' => $own, 'source' => FactSource::Openfootball, 'source_ref' => "$ref/goals1/$n",
        'retrieved_at' => '2026-12-01', 'confirmation' => $confirmation,
    ];
}

function cpcSync(): void
{
    $nation = fn (string $qid, string $name, int $sitelinks) => [
        'qid' => $qid, 'name' => $name, 'fifa_code' => null, 'confederation' => 'UEFA', 'sitelinks' => $sitelinks,
    ];
    $person = fn (string $qid, string $name, int $sitelinks) => [
        'qid' => $qid, 'name' => $name, 'born' => null, 'nation' => null, 'position' => null, 'spells' => [], 'sitelinks' => $sitelinks,
    ];
    $team = fn (string $qid, string $name, string $of, int $sitelinks) => [
        'qid' => $qid, 'name' => $name, 'nation' => $of, 'gender' => 'men', 'sitelinks' => $sitelinks,
    ];
    $league = 'Q990700';
    $lines = [
        'nations' => [$nation('Q990100', 'Ruritania', 120), $nation('Q990120', 'Sylvania', 70), $nation('Q990130', 'Moravia', 40)],
        'people' => [$person('Q990600', 'Ada Striker', 50), $person('Q990601', 'Bob Boots', 30), $person('Q990602', 'Cleo Header', 20)],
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
            cpcClub('Q990412', 'Wanderers', 'Q990100', 15),
            cpcClub('Q990413', 'Albion', 'Q990100', 25),
            cpcClub('Q990414', 'Hotspur', 'Q990100', 35),
        ],
        'national_teams' => [
            $team('Q990200', 'Ruritania national football team', 'Q990100', 90),
            $team('Q990220', 'Sylvania national football team', 'Q990120', 60),
            $team('Q990230', 'Moravia national football team', 'Q990130', 45),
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
            cpcEdition('Q990500', $league, '1990-91', 'Q990400', ['Q990401', 'Q990412']),
            // Dynamo wins another season, so it is no entrant.
            cpcEdition('Q990501', $league, '1991-92', 'Q990401', ['Q990413', 'Q990404']),
            cpcEdition('Q990502', $league, '1992-93', 'Q990400', ['Q990401']),
            cpcEdition('Q990503', $league, '1993-94', 'Q990402', ['Q990403']),
            cpcEdition('Q990504', $league, '1994-95', 'Q990403', ['Q990412', 'Q990414']),
            cpcEdition('Q990505', $league, '1995-96', 'Q990404'),
            cpcEdition('Q990506', $league, '1996-97', 'Q990405'),
            cpcEdition('Q990507', $league, '1997-98', 'Q990406'),
            cpcEdition('Q990508', $league, '1998-99', 'Q990407'),
            // A final whose winner nobody gives.
            cpcEdition('Q990509', $league, '1999-00', null, ['Q990407']),
            cpcEdition('Q990510', 'Q19317', '1990', 'Q990200', ['Q990220']),
            cpcEdition('Q990511', 'Q19317', '1994', 'Q990230', ['Q990200']),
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

    $dir = CatalogueFixture::make(array_map(fn (array $rows) => fn () => $rows, $lines), from: '../empty');
    test()->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])->assertSuccessful();

    $final = ['stage' => Stage::Final];
    cpcTeamRows('Q990500', ['Q990400', 'Q990401'], $final);
    cpcTeamRows('Q990502', ['Q990400', 'Q990401'], $final);
    cpcTeamRows('Q990503', ['Q990402', 'Q990403'], $final);
    cpcTeamRows('Q990509', ['Q990407'], $final);
    cpcTeamRows('Q990510', ['Q990200', 'Q990220'], $final);
    cpcTeamRows('Q990511', ['Q990200', 'Q990230'], $final);
    // The league tables of two seasons: first place with its points.
    cpcTeamRows('Q990502', ['Q990400'], ['position' => 1, 'points' => 80]);
    cpcTeamRows('Q990505', ['Q990404'], ['position' => 1, 'points' => 70]);
    Edition::query()->whereKey(cpcId('Q990506'))->update(['host_nation_id' => cpcId('Q990120')]);
    Edition::query()->whereKey(cpcId('Q990507'))->update(['host_nation_id' => cpcId('Q990100')]);

    $match = cpcMatchRow(...);
    app(EntityWriter::class)->replaceMatches([
        // The widest margin of its edition counts, not the latest match.
        $match('Q990500', 'Q990400', 'Q990412', 5, 0, '1990-08-10'),
        $match('Q990500', 'Q990401', 'Q990400', 2, 1, '1990-08-17'),
        // A conflicting match never counts, however wide.
        $match('Q990503', 'Q990402', 'Q990403', 4, 0, '1993-08-10'),
        $match('Q990503', 'Q990403', 'Q990402', 0, 9, '1993-09-01', Confirmation::Conflicting),
        $match('Q990504', 'Q990414', 'Q990412', 3, 0, '1994-08-10'),
        // Finals: one per edition counts; a drawn final and an edition with two finals give none.
        $match('Q990500', 'Q990400', 'Q990401', 2, 0, '1991-05-20', round: 'Final'),
        $match('Q990502', 'Q990400', 'Q990401', 3, 1, '1993-05-20', round: 'Final'),
        $match('Q990503', 'Q990402', 'Q990404', 1, 1, '1994-05-20', round: 'Final'),
        $match('Q990504', 'Q990412', 'Q990414', 1, 0, '1995-05-20', round: 'Final'),
        $match('Q990504', 'Q990414', 'Q990413', 2, 1, '1995-05-27', round: 'Final'),
        $match('Q990508', 'Q990407', 'Q990406', 2, 0, '1999-03-01'),
        $match('Q990509', 'Q990407', 'Q990412', 1, 0, '2000-03-01'),
        // The same margin: the match with more goals (the winner is named first, also when it is away), then the
        // earlier day.
        $match('Q990530', 'Q990401', 'Q990410', 2, 0, '1990-09-10'),
        $match('Q990530', 'Q990410', 'Q990400', 1, 3, '1990-09-17'),
        $match('Q990530', 'Q990400', 'Q990411', 3, 1, '1990-09-24'),
        // A draw is no result.
        $match('Q990531', 'Q990401', 'Q990400', 1, 1, '1991-09-10'),
        $match('Q990510', 'Q990200', 'Q990220', 2, 1, '1990-06-10', round: 'Final'),
        $match('Q990511', 'Q990230', 'Q990200', 1, 0, '1994-07-17', round: 'Final'),
    ], '1990-01-01', '2000-12-31');

    // Goals: Ada scores twice in 1998-99 (an own goal does not count), Cleo three times and has one disputed goal, Bob
    // once in 1999-00.
    $ref = fn (string $edition, string $home, string $away) => "openfootball/football.json@abc123:$edition/$home-$away.json#/matches/0";
    $goals = $ref('Q990508', 'Q990407', 'Q990406');
    app(EntityWriter::class)->replaceGoals(cpcMatchId('Q990508', 'Q990407', 'Q990406'), [
        cpcGoal('Q990407', 'Q990600', 1, ref: $goals), cpcGoal('Q990407', 'Q990600', 2, ref: $goals), cpcGoal('Q990407', 'Q990600', 3, own: true, ref: $goals),
        cpcGoal('Q990407', 'Q990602', 4, ref: $goals), cpcGoal('Q990407', 'Q990602', 5, ref: $goals), cpcGoal('Q990407', 'Q990602', 6, ref: $goals),
        cpcGoal('Q990407', 'Q990602', 7, confirmation: Confirmation::Conflicting, ref: $goals),
    ]);
    app(EntityWriter::class)->replaceGoals(cpcMatchId('Q990509', 'Q990407', 'Q990412'), [
        cpcGoal('Q990407', 'Q990601', 1, ref: $ref('Q990509', 'Q990407', 'Q990412')),
    ]);
}

/** @return list<StepCandidate> */
function cpcCandidates(?int $asOfYear = 2026, int $min = 80): array
{
    return app(CompetitionClues::class)->candidates(['competition' => $min], $asOfYear);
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

/** @return list<array<int, mixed>> the clues as [type, rank, text, sitelinks, tags, fact, keys, match] */
function cpcRows(string $qid = 'Q990700'): array
{
    return array_map(fn (Clue $clue) => [$clue->type, $clue->rank, $clue->text, $clue->sitelinks, $clue->tags, $clue->fact, $clue->keys, $clue->match], cpcCandidate($qid)->clues);
}

function cpcOfType(string $type, string $qid = 'Q990700'): ?Clue
{
    return collect(cpcCandidate($qid)->clues)->first(fn (Clue $clue) => $clue->type === $type);
}

function cpcText(string $type, string $qid = 'Q990700'): ?string
{
    return cpcOfType($type, $qid)?->text;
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

it('words every row of the ladder, with the sitelinks, tags, fact, keys and match of what a clue names', function () {
    cpcSync();

    $match = fn (string $edition, string $pair) => "match:openfootball/football.json@abc123:$edition/$pair.json#/matches/0";

    expect(cpcRows())->toBe([
        // The least known runner-up of a decided final: Brigadiers lost the 1993-94 final.
        ['runners_up', 1, 'Brigadiers were runners-up in 1993-94', 10, ['Q990403'], 'runners_up:Q990503', ['edition:Q990503', 'entity:Q990403'],
            ['rule' => 'runner_up', 'season' => '1993-94', 'team' => 'Q990403']],
        // The least known loser of a final that is one match, not drawn, not conflicting: 1990-91 and 1992-93 tie on
        // Athletic, the earlier year counts. The 1993-94 final is drawn, the 1994-95 edition has two finals.
        ['final', 2, 'Rovers beat Athletic 2-0 in its 1990-91 final', 60, ['Q990400', 'Q990401'], 'final:Q990500', ['edition:Q990500', 'entity:Q990400', 'entity:Q990401'],
            ['rule' => 'final', 'season' => '1990-91', 'winner' => 'Q990400', 'loser' => 'Q990401', 'for' => 2, 'against' => 0]],
        // Rovers (1992-93) has points too, but the final named it already; Dynamo is the other first place.
        ['points', 3, 'Dynamo won it with 70 points in 1995-96', 20, ['Q990404'], 'points:Q990505', ['edition:Q990505', 'entity:Q990404'],
            ['rule' => 'points', 'season' => '1995-96', 'team' => 'Q990404', 'points' => 70]],
        // Sylvania (70) is less known than Ruritania (120).
        ['host', 4, 'Hosted by Sylvania in 1996-97', 70, ['Q990120'], 'host:Q990506', ['edition:Q990506', 'entity:Q990120'],
            ['rule' => 'host', 'season' => '1996-97', 'nation' => 'Q990120']],
        // City, Brigadiers, Dynamo and Spartak are named or their season is: Town is the least known winner that is left.
        ['winners', 5, 'Won by Town in 1997-98', 40, ['Q990406'], 'winner:Q990406', ['edition:Q990507', 'entity:Q990406'],
            ['rule' => 'winner', 'season' => '1997-98', 'team' => 'Q990406']],
        // The widest win of 1994-95; the 9-0 of 1993-94 is conflicting and the other seasons are named by harder types.
        ['result', 6, 'Hotspur beat Wanderers 3-0 in it in 1994-95', 15, ['Q990414', 'Q990412'], $match('Q990504', 'Q990414-Q990412'),
            ['edition:Q990504', 'entity:Q990414', 'entity:Q990412'], null],
        // Ada (50) and Bob (30): the less known one of the seasons that are left.
        ['top_scorer', 7, 'Bob Boots scored 1 goal in it in 1999-00', 30, ['Q990601'], 'top_scorer:Q990509', ['edition:Q990509', 'entity:Q990601'], null],
        ['type', 8, 'Contested by clubs from Ruritania', 120, ['Q990100'], 'type', ['entity:Q990100'],
            ['rule' => 'type', 'type' => 'league', 'nation' => 'Q990100']],
        // The best known winner of a season no other type took.
        ['top_winner', 9, 'Won by United in 1998-99', 100, ['Q990407'], 'winner:Q990407', ['edition:Q990508', 'entity:Q990407'], null],
    ]);
});

it('names a national team by its nation and tags both', function () {
    cpcSync();

    expect(cpcRows('Q19317'))->toBe([
        ['runners_up', 1, 'Sylvania were runners-up in 1990', 60, ['Q990220', 'Q990120'], 'runners_up:Q990510', ['edition:Q990510', 'entity:Q990120'],
            ['rule' => 'runner_up', 'season' => '1990', 'team' => 'Q990120']],
        ['final', 2, 'Moravia beat Ruritania 1-0 in its 1994 final', 45, ['Q990230', 'Q990130', 'Q990200', 'Q990100'], 'final:Q990511',
            ['edition:Q990511', 'entity:Q990130', 'entity:Q990100'],
            ['rule' => 'final', 'season' => '1994', 'winner' => 'Q990130', 'loser' => 'Q990100', 'for' => 1, 'against' => 0]],
        ['type', 8, 'Contested by national teams', 0, [], 'type', [], ['rule' => 'type', 'type' => 'international']],
    ]);
});

it('gives each type of a candidate a season and a team no harder type took', function () {
    cpcSync();

    foreach (cpcCandidates() as $candidate) {
        $types = array_map(fn (Clue $clue) => $clue->type, $candidate->clues);
        $keys = array_merge(...array_map(fn (Clue $clue) => $clue->keys, $candidate->clues));

        expect($types)->toBe(array_values(array_unique($types)))
            ->and($keys)->toBe(array_values(array_unique($keys)))
            ->and(array_diff($types, ['runners_up', 'final', 'points', 'host', 'winners', 'result', 'top_scorer', 'type', 'top_winner']))->toBe([]);
    }
});

it('gives no runner-up without a final and none from an edition with a conflicting finalist row', function () {
    cpcSync();
    cpcTeamRows('Q990503', ['Q990402'], ['confirmation' => Confirmation::Conflicting]);

    // The 1993-94 edition is out; the least known of the other finalists is Athletic.
    expect(cpcText('runners_up'))->toBe('Athletic were runners-up in 1990-91')
        ->and(cpcTexts())->toContain('Won by City in 1993-94');

    foreach (['Q990500', 'Q990502', 'Q990503'] as $edition) {
        cpcTeamRows($edition, ['Q990400', 'Q990401', 'Q990402', 'Q990403'], ['stage' => null]);
    }

    expect(cpcOfType('runners_up'))->toBeNull();
});

it('takes the final of an edition that is one match, not drawn and not conflicting', function () {
    cpcSync();

    // The first final is conflicting: the 1992-93 one is next. The drawn 1993-94 final and the two finals of 1994-95
    // give nothing.
    FootballMatch::query()->where('edition_id', cpcId('Q990500'))->where('round', 'Final')->update(['confirmation' => Confirmation::Conflicting]);
    expect(cpcText('final'))->toBe('Rovers beat Athletic 3-1 in its 1992-93 final');

    FootballMatch::query()->whereIn('edition_id', [cpcId('Q990500'), cpcId('Q990502')])->update(['round' => null]);
    expect(cpcOfType('final'))->toBeNull();
});

it('gives no final from a match without a source page', function () {
    cpcSync();
    FootballMatch::query()->where('edition_id', cpcId('Q990500'))->where('round', 'Final')->update(['source_ref' => 'not a reference']);

    expect(cpcText('final'))->toBe('Rovers beat Athletic 3-1 in its 1992-93 final');
});

it('gives the points of the only first place of a season, from a row that is not conflicting', function () {
    cpcSync();
    cpcTeamRows('Q990505', ['Q990404'], ['confirmation' => Confirmation::Conflicting]);

    // Dynamo's row is conflicting, and Rovers (1992-93) is named by the final.
    expect(cpcOfType('points'))->toBeNull();

    cpcTeamRows('Q990505', ['Q990404'], ['confirmation' => Confirmation::Single, 'points' => null]);
    expect(cpcOfType('points'))->toBeNull();

    cpcTeamRows('Q990505', ['Q990404'], ['confirmation' => Confirmation::Single, 'points' => 1]);
    expect(cpcText('points'))->toBe('Dynamo won it with 1 point in 1995-96');
});

it('gives the host of an edition that has a source page and is not conflicting', function () {
    cpcSync();
    Edition::query()->whereKey(cpcId('Q990506'))->update(['source_ref' => 'not a reference']);

    expect(cpcText('host'))->toBe('Hosted by Ruritania in 1997-98');

    Edition::query()->whereKey(cpcId('Q990507'))->update(['host_nation_id' => null]);
    expect(cpcOfType('host'))->toBeNull();
});

it('names the person with the most goals of a season, own goals and disputed goals left out', function () {
    cpcSync();
    app(EntityWriter::class)->replaceGoals(cpcMatchId('Q990509', 'Q990407', 'Q990412'), []);

    // Cleo has three goals and a disputed one: nothing of her counts, Ada has two (her own goal does not count).
    expect(cpcText('top_scorer'))->toBe('Ada Striker scored 2 goals in it in 1998-99')
        ->and(cpcClue('Ada Striker scored 2 goals in it in 1998-99')->tags)->toBe(['Q990600']);

    Goal::query()->where('person_id', cpcId('Q990600'))->update(['person_id' => null]);
    expect(cpcOfType('top_scorer'))->toBeNull();
});

it('gives no top scorer of an edition that only has goals of a conflicting match', function () {
    cpcSync();
    FootballMatch::query()->where('edition_id', cpcId('Q990509'))->update(['confirmation' => Confirmation::Conflicting]);

    expect(cpcText('top_scorer'))->toBe('Ada Striker scored 2 goals in it in 1998-99');
});

it('breaks a tie of margins by the goals, then the earlier day, and names the winner first', function () {
    cpcSync();
    // Without a winner no other type names Rovers or the 1990-91 season first.
    app(EntityWriter::class)->replaceHonours(cpcId('Q990530'), []);
    app(EntityWriter::class)->replaceHonours(cpcId('Q990531'), []);

    // Q990530: 2-0 (margin 2, 2 goals), a 3-1 won by the away side (margin 2, 4 goals) and a 3-1 on a later day.
    $clue = cpcClue('Rovers beat Corinthians 3-1 in it in 1990-91', 'Q990701');

    expect($clue->tags)->toBe(['Q990400', 'Q990410'])
        ->and($clue->fact)->toBe('match:openfootball/football.json@abc123:Q990530/Q990410-Q990400.json#/matches/0')
        ->and($clue->match)->toBeNull();
});

it('says what kind of competition it is, with the nation of a league or cup', function () {
    cpcSync();

    expect(cpcTexts('Q18756'))->toBe(['Won by Rovers in 1990-91', 'Contested by clubs from across a continent'])
        // The competition's own nation, whatever the nations of its winners. The 1990-91 season is the winner's.
        ->and(cpcTexts('Q990701'))->toBe([
            'Won by Athletic in 1990-91', 'A knockout competition for clubs from Sylvania', 'Won by Rovers in 1991-92',
        ])
        ->and(cpcClue('A knockout competition for clubs from Sylvania', 'Q990701')->tags)->toBe(['Q990120'])
        ->and(cpcClue('A knockout competition for clubs from Sylvania', 'Q990701')->match)->toBe(['rule' => 'type', 'type' => 'cup', 'nation' => 'Q990120'])
        ->and(cpcTexts('Q990702'))->toBe(['Won by Rovers in 1990-91'])
        ->and(cpcTexts('Q990704'))->toBe(['Won by Corinthians in 1991-92', 'Contested by clubs from Ruritania', 'Won by Rovers in 1990-91'])
        ->and(cpcTexts('Q990705'))->toBe(['Won by Nomads in 1991-92', 'Won by Rovers in 1990-91']);
});

it('cites the rows and the Wikidata pages the clues stand on', function () {
    cpcSync();

    $item = fn (string $qid) => "https://www.wikidata.org/wiki/$qid";
    $row = fn (string $subject, string $property, string $ref) => [['url' => $item($subject), 'note' => "Wikidata $property: $subject\$$ref, retrieved 2026-12-01"]];
    $column = fn (string $qid, string $what) => ['url' => $item($qid), 'note' => "Wikidata $what: $qid"];
    $file = fn (string $kind, string $edition, string $pair, string $tail = '') => [[
        'url' => "https://github.com/openfootball/football.json/blob/abc123/$edition/$pair.json",
        'note' => "openfootball $kind: openfootball/football.json@abc123:$edition/$pair.json#/matches/0$tail, retrieved 2026-12-01",
    ]];

    expect(cpcOfType('runners_up')->sources)->toBe($row('Q990503', 'P1923', 'team-Q990403'))
        ->and(cpcOfType('final')->sources)->toBe($file('match', 'Q990500', 'Q990400-Q990401'))
        ->and(cpcOfType('points')->sources)->toBe($row('Q990505', 'P1923', 'team-Q990404'))
        ->and(cpcOfType('host')->sources)->toBe($row('Q990506', 'host nation', 'edition'))
        ->and(cpcOfType('winners')->sources)->toBe($row('Q990507', 'P1346', 'winner'))
        ->and(cpcOfType('result')->sources)->toBe($file('match', 'Q990504', 'Q990414-Q990412'))
        ->and(cpcOfType('top_scorer')->sources)->toBe($file('goal', 'Q990509', 'Q990407-Q990412', '/goals1/1'))
        ->and(cpcOfType('type')->sources)->toBe([$column('Q990700', 'competition type and nation')])
        ->and(cpcOfType('type', 'Q19317')->sources)->toBe([$column('Q19317', 'competition type')]);
});

it('gives no result from a match without a source page', function () {
    cpcSync();
    FootballMatch::query()->where('edition_id', cpcId('Q990504'))->update(['source_ref' => 'not a reference']);

    // The next widest win of an edition no harder type took is the 1-0 of 1999-00; Bob then scores in another season.
    expect(cpcText('result'))->toBe('United beat Wanderers 1-0 in it in 1999-00')
        ->and(cpcText('top_scorer'))->toBe('Ada Striker scored 2 goals in it in 1998-99');
});

it('uses single, confirmed and unmarked winners and nothing of an edition with a conflicting one', function () {
    cpcSync();

    foreach ([null, Confirmation::Confirmed, Confirmation::Single] as $confirmation) {
        cpcHonourConfirmation('Q990503', $confirmation);
        expect(cpcTexts())->toContain('Brigadiers were runners-up in 1993-94');
    }

    cpcHonourConfirmation('Q990503', Confirmation::Conflicting);

    $texts = cpcTexts();
    expect($texts)->toContain('Athletic were runners-up in 1990-91')
        ->and(array_values(array_filter($texts, fn (string $text) => str_contains($text, '1993-94'))))->toBe([]);
});

it('takes only editions that ended before the as-of year', function () {
    cpcSync();

    // Two seasons are closed: the runner-up takes the first, and the winner of the second is named already.
    expect(cpcTexts(asOfYear: 1993))->toBe(['Athletic were runners-up in 1990-91', 'Contested by clubs from Ruritania'])
        ->and(cpcTexts(asOfYear: null))->toBe(['Contested by clubs from Ruritania'])
        ->and(cpcTexts('Q19317', null))->toBe(['Contested by national teams']);
});
