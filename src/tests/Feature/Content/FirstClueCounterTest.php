<?php

use App\Catalogue\EntityWriter;
use App\Content\Generation\FirstClueCounter;
use App\Enums\CompetitionType;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\SpellRole;
use App\Enums\Stage;
use App\Enums\TeamGender;
use App\Models\Entity;

// FirstClueCounter against a small catalogue written through EntityWriter (the tables the counter reads, no snapshot):
//
//   World Cup 2018 (Q880301, host Testland): Testland (Q880201, team Q880211) won the final 2-1 against Otherland (Q880202,
//   team Q880212); Thirdland (Q880203, team Q880213) went out in the group stage. Testland beat Thirdland 3-0 in the group
//   and won a semi-final shootout against it (a conflicting shootout of Otherland against Thirdland never counts).
//   Champions League 2022-23 (Q880302): Alpha (Q880101) won the final 3-1 against Beta (Q880102); Gamma (Q880103) went out
//   in the group stage and has a conflicting honour. League 2022-23 (Q880303): Alpha first with 90 points.
//   People Q8804nn: P1 to P8, see fccCatalogue().
//
// Every fact row is read from the tables; a row of confirmation `conflicting` counts for nothing.

const FCC_NATION_TESTLAND = 'Q880201';
const FCC_NATION_OTHERLAND = 'Q880202';
const FCC_NATION_THIRDLAND = 'Q880203';
const FCC_TEAM_TESTLAND = 'Q880211';
const FCC_TEAM_OTHERLAND = 'Q880212';
const FCC_TEAM_THIRDLAND = 'Q880213';
const FCC_ALPHA = 'Q880101';
const FCC_BETA = 'Q880102';
const FCC_GAMMA = 'Q880103';
const FCC_WC = 'Q880301';
const FCC_WC_2018 = 'Q880311';
const FCC_CL_2223 = 'Q880312';
const FCC_LG_2223 = 'Q880313';
const FCC_STADIUM_ONE = 'Q880401';
const FCC_STADIUM_TWO = 'Q880402';

/** @param  array<string, mixed>  $overrides */
function fccProv(array $overrides = []): array
{
    return ['source' => FactSource::Wikidata, 'source_ref' => 'Q1#P54', 'retrieved_at' => '2026-12-01', 'confirmation' => Confirmation::Single, ...$overrides];
}

/** @param  array<string, mixed>  $attributes */
function fccEntity(EntityKind $kind, string $qid, string $name, array $attributes = []): Entity
{
    return app(EntityWriter::class)->syncCatalogue($kind, $qid, $name, $attributes, false, 60);
}

function fccId(string $qid): int
{
    return (int) Entity::query()->where('wikidata_qid', $qid)->value('id');
}

/** @param  array<string, mixed>  $overrides */
function fccSpell(string $team, int $from, ?int $to, ?int $goals = null, array $overrides = []): array
{
    return [
        'team_id' => fccId($team), 'team_kind' => EntityKind::Club, 'started_on' => null, 'ended_on' => null, 'started_year' => $from,
        'ended_year' => $to, 'is_loan' => false, 'league_goals' => $goals, ...fccProv(), ...$overrides,
    ];
}

/** @param  array<string, mixed>  $overrides */
function fccSquad(string $team, string $person, ?int $shirt, array $overrides = []): array
{
    return ['team_id' => fccId($team), 'team_kind' => EntityKind::NationalTeam, 'person_id' => fccId($person), 'shirt_number' => $shirt, ...fccProv(), ...$overrides];
}

/** @param  array<string, mixed>  $overrides */
function fccTeamRow(string $team, EntityKind $kind, ?Stage $stage, ?int $position = null, ?int $points = null, array $overrides = []): array
{
    return ['team_id' => fccId($team), 'team_kind' => $kind, 'stage' => $stage, 'position' => $position, 'points' => $points, ...fccProv(), ...$overrides];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fccMatch(string $edition, string $round, string $day, string $home, string $away, int $homeScore, int $awayScore, EntityKind $kind, array $overrides = []): array
{
    return [
        'edition_id' => fccId($edition), 'round' => $round, 'played_on' => $day, 'home_team_id' => fccId($home), 'home_team_kind' => $kind,
        'away_team_id' => fccId($away), 'away_team_kind' => $kind, 'home_score' => $homeScore, 'away_score' => $awayScore, ...fccProv(), ...$overrides,
    ];
}

function fccMatchId(string $day, string $home): int
{
    return (int) DB::table('matches')->where('played_on', $day)->where('home_team_id', fccId($home))->value('id');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fccGoal(string $team, ?string $person, bool $own = false, array $overrides = []): array
{
    return ['team_id' => fccId($team), 'team_kind' => EntityKind::NationalTeam, 'person_id' => $person === null ? null : fccId($person), 'scorer_name' => 'Scorer',
        'own_goal' => $own, ...fccProv(), ...$overrides];
}

/** The people are Q8804<nn>: P1 Q880411 ... P8 Q880418. */
function fccPerson(int $n): string
{
    return 'Q8804'.(10 + $n);
}

function fccCatalogue(): void
{
    $writer = app(EntityWriter::class);
    $nations = [];
    foreach ([[FCC_NATION_TESTLAND, FCC_TEAM_TESTLAND, 'Testland'], [FCC_NATION_OTHERLAND, FCC_TEAM_OTHERLAND, 'Otherland'], [FCC_NATION_THIRDLAND, FCC_TEAM_THIRDLAND, 'Thirdland']] as [$nation, $team, $name]) {
        $nations[$nation] = fccEntity(EntityKind::Nation, $nation, $name);
        fccEntity(EntityKind::NationalTeam, $team, "$name men's national football team", ['nation_id' => $nations[$nation]->id, 'gender' => TeamGender::Men]);
    }
    $testland = $nations[FCC_NATION_TESTLAND]->id;
    $otherland = $nations[FCC_NATION_OTHERLAND]->id;

    fccEntity(EntityKind::Club, FCC_ALPHA, 'Alpha FC', ['city' => 'Alphaville', 'founded_year' => 1900, 'nation_id' => $testland]);
    fccEntity(EntityKind::Club, FCC_BETA, 'Beta FC', ['city' => 'Alphaville', 'founded_year' => 1900, 'nation_id' => $otherland]);
    fccEntity(EntityKind::Club, FCC_GAMMA, 'Gamma FC', ['city' => 'Gammaton', 'founded_year' => 1950, 'nation_id' => $testland]);
    fccEntity(EntityKind::Stadium, FCC_STADIUM_ONE, 'Ground One', ['city' => 'Alphaville', 'opened_year' => 1990, 'nation_id' => $testland]);
    fccEntity(EntityKind::Stadium, FCC_STADIUM_TWO, 'Ground Two', ['city' => 'Gammaton', 'opened_year' => 1990, 'nation_id' => $testland]);
    $writer->replaceClubStadiums(fccId(FCC_ALPHA), [['stadium_id' => fccId(FCC_STADIUM_ONE), 'from_year' => 1990, 'to_year' => null, ...fccProv()]]);
    $writer->replaceClubStadiums(fccId(FCC_BETA), [['stadium_id' => fccId(FCC_STADIUM_ONE), 'from_year' => 1995, 'to_year' => 2000, ...fccProv()]]);
    $writer->replaceClubStadiums(fccId(FCC_GAMMA), [['stadium_id' => fccId(FCC_STADIUM_TWO), 'from_year' => 1990, 'to_year' => null, ...fccProv()]]);

    $worldCup = fccEntity(EntityKind::Competition, FCC_WC, 'FIFA World Cup', ['type' => CompetitionType::International]);
    $champions = fccEntity(EntityKind::Competition, 'Q880302', 'Champions League', ['type' => CompetitionType::Continental]);
    $league = fccEntity(EntityKind::Competition, 'Q880303', 'Test League', ['type' => CompetitionType::League, 'nation_id' => $testland]);
    fccEntity(EntityKind::Competition, 'Q880304', 'Stateless League', ['type' => CompetitionType::League]);
    fccEntity(EntityKind::Edition, FCC_WC_2018, '2018 FIFA World Cup', ['competition_id' => $worldCup->id, 'season' => '2018', 'host_nation_id' => $testland]);
    fccEntity(EntityKind::Edition, FCC_CL_2223, '2022-23 Champions League', ['competition_id' => $champions->id, 'season' => '2022-23']);
    fccEntity(EntityKind::Edition, FCC_LG_2223, '2022-23 Test League', ['competition_id' => $league->id, 'season' => '2022-23']);

    foreach (range(1, 8) as $n) {
        fccEntity(EntityKind::Person, fccPerson($n), "Player $n");
    }

    // Edition teams and honours.
    $nt = EntityKind::NationalTeam;
    $writer->replaceEditionTeams(fccId(FCC_WC_2018), [
        fccTeamRow(FCC_TEAM_TESTLAND, $nt, Stage::Final, 1), fccTeamRow(FCC_TEAM_OTHERLAND, $nt, Stage::Final, 2), fccTeamRow(FCC_TEAM_THIRDLAND, $nt, Stage::Group, 3),
    ]);
    $writer->replaceHonours(fccId(FCC_WC_2018), [['winner_id' => fccId(FCC_TEAM_TESTLAND), ...fccProv()]]);
    $club = EntityKind::Club;
    $writer->replaceEditionTeams(fccId(FCC_CL_2223), [
        fccTeamRow(FCC_ALPHA, $club, Stage::Final, 1), fccTeamRow(FCC_BETA, $club, Stage::Final, 2), fccTeamRow(FCC_GAMMA, $club, Stage::Group, 3),
    ]);
    $writer->replaceHonours(fccId(FCC_CL_2223), [
        ['winner_id' => fccId(FCC_ALPHA), ...fccProv()], ['winner_id' => fccId(FCC_GAMMA), ...fccProv(['confirmation' => Confirmation::Conflicting])],
    ]);
    $writer->replaceEditionTeams(fccId(FCC_LG_2223), [fccTeamRow(FCC_ALPHA, $club, null, 1, 90), fccTeamRow(FCC_BETA, $club, null, 2, 80)]);

    // Squads: number 10 for Testland (P1), for Otherland (P2); number 7 for Testland (P3, and P4 on a conflicting row).
    $writer->replaceSquads(fccId(FCC_WC_2018), [
        fccSquad(FCC_TEAM_TESTLAND, fccPerson(1), 10), fccSquad(FCC_TEAM_OTHERLAND, fccPerson(2), 10), fccSquad(FCC_TEAM_TESTLAND, fccPerson(3), 7),
        fccSquad(FCC_TEAM_TESTLAND, fccPerson(4), 7, ['confirmation' => Confirmation::Conflicting]),
    ]);

    // Matches and goals of the World Cup 2018.
    $writer->replaceMatches([
        fccMatch(FCC_WC_2018, 'Final', '2018-07-15', FCC_TEAM_TESTLAND, FCC_TEAM_OTHERLAND, 2, 1, $nt),
        fccMatch(FCC_WC_2018, 'Group A', '2018-06-20', FCC_TEAM_TESTLAND, FCC_TEAM_THIRDLAND, 3, 0, $nt),
        fccMatch(FCC_WC_2018, 'Semi-final', '2018-07-10', FCC_TEAM_THIRDLAND, FCC_TEAM_TESTLAND, 1, 1, $nt),
        fccMatch(FCC_WC_2018, 'Quarter-final', '2018-07-05', FCC_TEAM_OTHERLAND, FCC_TEAM_THIRDLAND, 0, 0, $nt),
    ], '2018-06-01', '2018-07-31');
    $final = fccMatchId('2018-07-15', FCC_TEAM_TESTLAND);
    $group = fccMatchId('2018-06-20', FCC_TEAM_TESTLAND);
    $semi = fccMatchId('2018-07-10', FCC_TEAM_THIRDLAND);
    $quarter = fccMatchId('2018-07-05', FCC_TEAM_OTHERLAND);
    $writer->replaceGoals($final, [
        fccGoal(FCC_TEAM_TESTLAND, fccPerson(1)), fccGoal(FCC_TEAM_TESTLAND, fccPerson(1)), fccGoal(FCC_TEAM_OTHERLAND, fccPerson(2)),
        fccGoal(FCC_TEAM_TESTLAND, fccPerson(5), true),
    ]);
    $writer->replaceGoals($group, [
        fccGoal(FCC_TEAM_TESTLAND, fccPerson(1)), fccGoal(FCC_TEAM_TESTLAND, fccPerson(3)), fccGoal(FCC_TEAM_TESTLAND, fccPerson(3)),
        fccGoal(FCC_TEAM_TESTLAND, fccPerson(7)), fccGoal(FCC_TEAM_TESTLAND, fccPerson(7)),
        fccGoal(FCC_TEAM_TESTLAND, fccPerson(6), false, ['confirmation' => Confirmation::Conflicting]), fccGoal(FCC_TEAM_TESTLAND, null),
    ]);
    $writer->replaceShootouts([$semi, $quarter], [
        ['match_id' => $semi, 'winner_team_id' => fccId(FCC_TEAM_TESTLAND), 'winner_team_kind' => $nt, ...fccProv()],
        ['match_id' => $quarter, 'winner_team_id' => fccId(FCC_TEAM_OTHERLAND), 'winner_team_kind' => $nt, ...fccProv(['confirmation' => Confirmation::Conflicting])],
    ]);

    // Club matches of the Champions League.
    $writer->replaceMatches([
        fccMatch(FCC_CL_2223, 'Final', '2023-06-10', FCC_ALPHA, FCC_BETA, 3, 1, $club),
        fccMatch(FCC_CL_2223, 'Group A', '2022-10-10', FCC_GAMMA, FCC_BETA, 5, 5, $club, ['confirmation' => Confirmation::Conflicting]),
    ], '2022-09-01', '2023-06-30');

    // Spells: P1 Alpha 2010-2015 (10 goals) then Beta 2015-2020; P2 Alpha 2010-2015 (40) then Beta 2016-2020; P3 Alpha 2010-2015
    // (40); P4 Alpha 2010-2015 on a conflicting row; P6 coached Alpha 2010-2015.
    $alpha = fn (?int $goals, array $o = []): array => fccSpell(FCC_ALPHA, 2010, 2015, $goals, $o);
    $writer->replaceSpells(fccId(fccPerson(1)), [$alpha(10), fccSpell(FCC_BETA, 2015, 2020)]);
    $writer->replaceSpells(fccId(fccPerson(2)), [$alpha(40), fccSpell(FCC_BETA, 2016, 2020)]);
    $writer->replaceSpells(fccId(fccPerson(3)), [$alpha(40)]);
    $writer->replaceSpells(fccId(fccPerson(4)), [$alpha(40, ['confirmation' => Confirmation::Conflicting])]);
    DB::table('spells')->insert(['person_id' => fccId(fccPerson(6)), 'team_id' => fccId(FCC_ALPHA), 'team_kind' => 'club', 'role' => SpellRole::Coach->value,
        'is_loan' => false, 'started_year' => 2010, 'ended_year' => 2015, 'league_goals' => 40]);
}

beforeEach(fn () => fccCatalogue());

it('counts the entities a first clue is true of', function (string $kind, array $match, int $expected) {
    expect((new FirstClueCounter)->count($kind, $match))->toBe($expected);
})->with([
    // players
    'shirt: one person with the number in the team' => ['player', ['rule' => 'shirt', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND, 'number' => 10], 1],
    'shirt: the nation stands for its national teams' => ['player', ['rule' => 'shirt', 'edition' => FCC_WC_2018, 'team' => FCC_NATION_OTHERLAND, 'number' => 10], 1],
    'shirt: a conflicting squad row is no one' => ['player', ['rule' => 'shirt', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND, 'number' => 7], 1],
    'shirt: nobody wore it' => ['player', ['rule' => 'shirt', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND, 'number' => 99], 0],
    'tournament_goals: three goals' => ['player', ['rule' => 'tournament_goals', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND, 'goals' => 3], 1],
    'tournament_goals: two goals, own goal and conflicting goal not counted' => ['player', ['rule' => 'tournament_goals', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND, 'goals' => 2], 2],
    'tournament_goals: one goal for the other team' => ['player', ['rule' => 'tournament_goals', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_OTHERLAND, 'goals' => 1], 1],
    'tournament_goals: only an own goal or a conflicting goal is no goal' => ['player', ['rule' => 'tournament_goals', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND, 'goals' => 1], 0],
    'final_goal: scorers of the final, no own goal' => ['player', ['rule' => 'final_goal', 'edition' => FCC_WC_2018], 2],
    'final_goal: an edition without a final' => ['player', ['rule' => 'final_goal', 'edition' => FCC_LG_2223], 0],
    'two_clubs: ended at the first club and started at the second the same year' => ['player', ['rule' => 'two_clubs', 'first' => FCC_ALPHA, 'second' => FCC_BETA, 'year' => 2015], 1],
    'two_clubs: another year' => ['player', ['rule' => 'two_clubs', 'first' => FCC_ALPHA, 'second' => FCC_BETA, 'year' => 2016], 0],
    'club_spell: conflicting spell and coach spell not counted' => ['player', ['rule' => 'club_spell', 'club' => FCC_ALPHA, 'from' => 2010, 'to' => 2015], 3],
    'club_spell: another range' => ['player', ['rule' => 'club_spell', 'club' => FCC_ALPHA, 'from' => 2010, 'to' => 2016], 0],
    'club_goals: the goals of the spell' => ['player', ['rule' => 'club_goals', 'club' => FCC_ALPHA, 'from' => 2010, 'to' => 2015, 'goals' => 40], 2],
    'club_goals: ten goals' => ['player', ['rule' => 'club_goals', 'club' => FCC_ALPHA, 'from' => 2010, 'to' => 2015, 'goals' => 10], 1],
    'title: the squad of the team' => ['player', ['rule' => 'title', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND], 2],
    'title: with the number' => ['player', ['rule' => 'title', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND, 'number' => 7], 1],
    'player: a QID the catalogue lacks is true of nobody' => ['player', ['rule' => 'shirt', 'edition' => FCC_WC_2018, 'team' => 'Q1', 'number' => 10], 0],
    // clubs
    'club stage' => ['club', ['rule' => 'stage', 'edition' => FCC_CL_2223, 'stage' => 'final'], 2],
    'club honour: a conflicting honour is no winner' => ['club', ['rule' => 'honour', 'edition' => FCC_CL_2223], 1],
    'club final: won' => ['club', ['rule' => 'final', 'edition' => FCC_CL_2223, 'opponent' => FCC_BETA, 'won' => 1], 1],
    'club final: lost' => ['club', ['rule' => 'final', 'edition' => FCC_CL_2223, 'opponent' => FCC_ALPHA, 'won' => 0], 1],
    'club final: won against the other one' => ['club', ['rule' => 'final', 'edition' => FCC_CL_2223, 'opponent' => FCC_ALPHA, 'won' => 1], 0],
    'club result: a conflicting match is no result' => ['club', ['rule' => 'result', 'edition' => FCC_CL_2223, 'opponent' => FCC_BETA, 'for' => 5, 'against' => 5], 0],
    'club result' => ['club', ['rule' => 'result', 'edition' => FCC_CL_2223, 'opponent' => FCC_BETA, 'for' => 3, 'against' => 1], 1],
    'club runner_up' => ['club', ['rule' => 'runner_up', 'edition' => FCC_CL_2223], 1],
    'club place' => ['club', ['rule' => 'place', 'city' => 'Alphaville'], 2],
    'club place with its nation' => ['club', ['rule' => 'place', 'city' => 'Alphaville', 'nation' => FCC_NATION_TESTLAND], 1],
    'club place: an unknown nation' => ['club', ['rule' => 'place', 'city' => 'Alphaville', 'nation' => 'Q1'], 0],
    'club founded' => ['club', ['rule' => 'founded', 'year' => 1900], 2],
    'club stadium: a closed row is no home' => ['club', ['rule' => 'stadium', 'stadium' => FCC_STADIUM_ONE], 1],
    // nations (through their national teams)
    'nation stage' => ['nation', ['rule' => 'stage', 'edition' => FCC_WC_2018, 'stage' => 'final'], 2],
    'nation exit' => ['nation', ['rule' => 'exit', 'edition' => FCC_WC_2018, 'stage' => 'group'], 1],
    'nation honour' => ['nation', ['rule' => 'honour', 'edition' => FCC_WC_2018], 1],
    'nation final: the opponent as a nation' => ['nation', ['rule' => 'final', 'edition' => FCC_WC_2018, 'opponent' => FCC_NATION_OTHERLAND, 'won' => 1], 1],
    'nation final: the opponent as a team, lost' => ['nation', ['rule' => 'final', 'edition' => FCC_WC_2018, 'opponent' => FCC_TEAM_TESTLAND, 'won' => 0], 1],
    'nation result' => ['nation', ['rule' => 'result', 'edition' => FCC_WC_2018, 'opponent' => FCC_NATION_THIRDLAND, 'for' => 3, 'against' => 0], 1],
    'nation shootout: a conflicting shootout is no win' => ['nation', ['rule' => 'shootout', 'edition' => FCC_WC_2018, 'opponent' => FCC_NATION_THIRDLAND], 1],
    'nation host' => ['nation', ['rule' => 'host', 'edition' => FCC_WC_2018], 1],
    'nation host: an edition without a host' => ['nation', ['rule' => 'host', 'edition' => FCC_CL_2223], 0],
    // stadiums
    'stadium club_title: through the winner, not the conflicting honour' => ['stadium', ['rule' => 'club_title', 'edition' => FCC_CL_2223], 1],
    'stadium club_stage: two clubs at one stadium count once' => ['stadium', ['rule' => 'club_stage', 'edition' => FCC_CL_2223, 'stage' => 'final'], 1],
    'stadium club_founded' => ['stadium', ['rule' => 'club_founded', 'year' => 1900], 1],
    'stadium opened' => ['stadium', ['rule' => 'opened', 'year' => 1990], 2],
    'stadium in_use' => ['stadium', ['rule' => 'in_use', 'year' => 1990], 2],
    'stadium in_use: one' => ['stadium', ['rule' => 'in_use', 'year' => 1995], 1],
    'stadium place' => ['stadium', ['rule' => 'place', 'city' => 'Alphaville'], 1],
    'stadium place: another nation' => ['stadium', ['rule' => 'place', 'city' => 'Alphaville', 'nation' => FCC_NATION_OTHERLAND], 0],
    // competitions
    'competition final' => ['competition', ['rule' => 'final', 'season' => '2018', 'winner' => FCC_TEAM_TESTLAND, 'loser' => FCC_TEAM_OTHERLAND, 'for' => 2, 'against' => 1], 1],
    'competition final: the score the other way round' => ['competition', ['rule' => 'final', 'season' => '2018', 'winner' => FCC_TEAM_TESTLAND, 'loser' => FCC_TEAM_OTHERLAND, 'for' => 1, 'against' => 2], 0],
    'competition final of clubs' => ['competition', ['rule' => 'final', 'season' => '2022-23', 'winner' => FCC_ALPHA, 'loser' => FCC_BETA, 'for' => 3, 'against' => 1], 1],
    'competition winner' => ['competition', ['rule' => 'winner', 'season' => '2022-23', 'team' => FCC_ALPHA], 1],
    'competition winner: a conflicting honour is no win' => ['competition', ['rule' => 'winner', 'season' => '2022-23', 'team' => FCC_GAMMA], 0],
    'competition runner_up' => ['competition', ['rule' => 'runner_up', 'season' => '2018', 'team' => FCC_TEAM_OTHERLAND], 1],
    'competition runner_up: the winner is no runner-up' => ['competition', ['rule' => 'runner_up', 'season' => '2018', 'team' => FCC_TEAM_TESTLAND], 0],
    'competition host' => ['competition', ['rule' => 'host', 'season' => '2018', 'nation' => FCC_NATION_TESTLAND], 1],
    'competition host: another season' => ['competition', ['rule' => 'host', 'season' => '2022-23', 'nation' => FCC_NATION_TESTLAND], 0],
    'competition points' => ['competition', ['rule' => 'points', 'season' => '2022-23', 'team' => FCC_ALPHA, 'points' => 90], 1],
    'competition points: second place does not count' => ['competition', ['rule' => 'points', 'season' => '2022-23', 'team' => FCC_BETA, 'points' => 80], 0],
    'competition type' => ['competition', ['rule' => 'type', 'type' => 'league'], 2],
    'competition type with its nation' => ['competition', ['rule' => 'type', 'type' => 'league', 'nation' => FCC_NATION_TESTLAND], 1],
]);

it('decides a final by goals, then penalties, then the shootout row', function () {
    $counter = fn () => new FirstClueCounter;
    $won = fn (string $opponent): array => ['rule' => 'final', 'edition' => FCC_WC_2018, 'opponent' => $opponent, 'won' => 1];

    // 1-1 with no penalties and no shootout row: no winner.
    DB::table('matches')->where('round', 'Final')->update(['home_score' => 1, 'away_score' => 1]);
    expect($counter()->count('nation', $won(FCC_NATION_OTHERLAND)))->toBe(0)
        ->and($counter()->count('nation', $won(FCC_NATION_TESTLAND)))->toBe(0);

    // Penalties 2-4: the away team (Otherland) won.
    DB::table('matches')->where('round', 'Final')->update(['home_pens' => 2, 'away_pens' => 4]);
    expect($counter()->count('nation', $won(FCC_NATION_TESTLAND)))->toBe(1)
        ->and($counter()->count('nation', $won(FCC_NATION_OTHERLAND)))->toBe(0);

    // No penalties but a shootout row for Testland.
    DB::table('matches')->where('round', 'Final')->update(['home_pens' => null, 'away_pens' => null]);
    $match = fccMatchId('2018-07-15', FCC_TEAM_TESTLAND);
    app(EntityWriter::class)->replaceShootouts([$match], [['match_id' => $match, 'winner_team_id' => fccId(FCC_TEAM_TESTLAND), 'winner_team_kind' => EntityKind::NationalTeam, ...fccProv()]]);
    expect($counter()->count('nation', $won(FCC_NATION_OTHERLAND)))->toBe(1);
});

it('leaves a conflicting match out of every count', function () {
    DB::table('matches')->update(['confirmation' => Confirmation::Conflicting->value]);
    $counter = new FirstClueCounter;

    expect($counter->count('player', ['rule' => 'final_goal', 'edition' => FCC_WC_2018]))->toBe(0)
        ->and($counter->count('player', ['rule' => 'tournament_goals', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND, 'goals' => 3]))->toBe(0)
        ->and($counter->count('nation', ['rule' => 'result', 'edition' => FCC_WC_2018, 'opponent' => FCC_NATION_THIRDLAND, 'for' => 3, 'against' => 0]))->toBe(0)
        ->and($counter->count('competition', ['rule' => 'final', 'season' => '2018', 'winner' => FCC_TEAM_TESTLAND, 'loser' => FCC_TEAM_OTHERLAND, 'for' => 2, 'against' => 1]))->toBe(0);
});

it('keeps a count for the same kind and match', function () {
    $counter = new FirstClueCounter;
    $match = ['rule' => 'founded', 'year' => 1900];

    expect($counter->count('club', $match))->toBe(2);

    DB::table('clubs')->update(['founded_year' => 1800]);

    expect($counter->count('club', $match))->toBe(2)
        ->and((new FirstClueCounter)->count('club', $match))->toBe(0);
});

it('throws on an unknown rule or a rule that does not count the kind', function (string $kind, array $match) {
    expect(fn () => (new FirstClueCounter)->count($kind, $match))->toThrow(InvalidArgumentException::class);
})->with([
    'unknown rule' => ['player', ['rule' => 'nonsense']],
    'no rule' => ['player', []],
    'a rule of another kind' => ['club', ['rule' => 'shirt', 'edition' => FCC_WC_2018, 'team' => FCC_TEAM_TESTLAND, 'number' => 10]],
]);

it('has a rule for every kind it lists', function () {
    foreach (FirstClueCounter::RULES as $rule => $kinds) {
        expect($kinds)->not->toBeEmpty()->and(array_diff($kinds, ['player', 'club', 'nation', 'stadium', 'competition']))->toBe([]);
    }
});
