<?php

use App\Catalogue\EntityWriter;
use App\Enums\CompetitionType;
use App\Enums\Confirmation;
use App\Enums\DatePrecision;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\Stage;
use App\Enums\TeamGender;
use App\Models\ClubStadium;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\FootballMatch;
use App\Models\Goal;
use App\Models\Honour;
use App\Models\Shootout;
use App\Models\Spell;
use App\Models\Squad;
use App\Models\TeamName;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// The replace* methods of EntityWriter for the facts of #24: matches, goals, shootouts, team_names, edition_teams,
// squads, honours, and the spells and club_stadiums columns that came with it.

function factsWriter(): EntityWriter
{
    return app(EntityWriter::class);
}

function factsTeam(string $name, EntityKind $kind = EntityKind::NationalTeam): Entity
{
    return factsWriter()->create($kind, $name, $kind === EntityKind::NationalTeam ? ['gender' => TeamGender::Men] : []);
}

/** The edition entity of a new competition. */
function factsEdition(string $name = '2022 World Cup'): Entity
{
    $competition = factsWriter()->create(EntityKind::Competition, "$name Cup", ['type' => CompetitionType::International]);

    return factsWriter()->create(EntityKind::Edition, $name, ['competition_id' => $competition->id, 'season' => '2022']);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function factsProvenance(array $overrides = []): array
{
    return [
        'source' => FactSource::Martj42, 'source_ref' => 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:results.csv#L10',
        'retrieved_at' => '2026-12-01', 'confirmation' => Confirmation::Single, ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function factsMatch(Entity $home, Entity $away, string $day = '2022-11-20', array $overrides = []): array
{
    return [
        'edition_id' => null, 'tournament' => 'FIFA World Cup', 'round' => null, 'played_on' => $day,
        'home_team_id' => $home->id, 'home_team_kind' => EntityKind::NationalTeam,
        'away_team_id' => $away->id, 'away_team_kind' => EntityKind::NationalTeam,
        'home_score' => 2, 'away_score' => 0, ...factsProvenance(), ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function factsGoal(Entity $team, string $scorer, ?int $minute, array $overrides = []): array
{
    return [
        'team_id' => $team->id, 'team_kind' => EntityKind::NationalTeam, 'person_id' => null, 'scorer_name' => $scorer,
        'minute' => $minute, 'stoppage' => null, 'penalty' => false, 'own_goal' => false, ...factsProvenance(), ...$overrides,
    ];
}

/**
 * Runs $fn and returns what it wrote: every insert, update and delete statement.
 *
 * @return list<string>
 */
function factsWrites(Closure $fn): array
{
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $fn();

    return $writes;
}

// Matches

it('replaceMatches inserts, updates and deletes only what differs and writes nothing the second time', function () {
    $a = factsTeam('Qatar');
    $b = factsTeam('Ecuador');
    $c = factsTeam('England');
    $first = factsMatch($a, $b, '2022-11-20');
    $second = factsMatch($c, $b, '2022-11-29', ['home_score' => 1, 'away_score' => 1, 'home_ht' => 0, 'away_ht' => 1, 'neutral' => true, 'city' => 'Al Khor', 'country' => 'Qatar', 'round' => 'Group A']);

    expect(factsWriter()->replaceMatches([$first, $second], '2022-01-01', '2022-12-31'))->toBe(['created' => 2, 'updated' => 0, 'deleted' => 0]);

    $ids = FootballMatch::query()->orderBy('played_on')->pluck('id')->all();
    expect(factsWrites(fn () => expect(factsWriter()->replaceMatches([$second, $first], '2022-01-01', '2022-12-31'))
        ->toBe(['created' => 0, 'updated' => 0, 'deleted' => 0])))->toBe([]);

    // Another score and another confirmation: one update, the same row.
    $changed = [...$first, 'home_score' => 3, ...factsProvenance(['source' => FactSource::Openfootball, 'second_source' => FactSource::Martj42, 'second_source_ref' => 'ref-2', 'second_retrieved_at' => '2026-12-02', 'confirmation' => Confirmation::Confirmed])];
    expect(factsWriter()->replaceMatches([$changed, $second], '2022-01-01', '2022-12-31'))->toBe(['created' => 0, 'updated' => 1, 'deleted' => 0])
        ->and(FootballMatch::query()->orderBy('played_on')->pluck('id')->all())->toBe($ids);

    $stored = FootballMatch::query()->findOrFail($ids[0]);
    expect($stored->home_score)->toBe(3)
        ->and($stored->source)->toBe(FactSource::Openfootball)
        ->and($stored->second_source)->toBe(FactSource::Martj42)
        ->and($stored->second_retrieved_at?->format('Y-m-d'))->toBe('2026-12-02')
        ->and($stored->confirmation)->toBe(Confirmation::Confirmed)
        ->and($stored->played_on->format('Y-m-d'))->toBe('2022-11-20')
        ->and($stored->played_precision)->toBe(DatePrecision::Day)
        ->and($stored->home_team_kind)->toBe(EntityKind::NationalTeam)
        ->and(EntityWriter::matchKey(EntityWriter::matchRow($stored)))->toBe(EntityWriter::matchKey($changed));

    // One match missing from the rows is deleted; one outside the range stays.
    $outside = factsMatch($a, $c, '2023-01-05');
    factsWriter()->replaceMatches([$outside], '2023-01-01', '2023-12-31');
    expect(factsWriter()->replaceMatches([$second], '2022-01-01', '2022-12-31'))->toBe(['created' => 0, 'updated' => 0, 'deleted' => 1])
        ->and(FootballMatch::query()->orderBy('played_on')->get()->map(fn (FootballMatch $m) => $m->played_on->format('Y-m-d'))->all())
        ->toBe(['2022-11-29', '2023-01-05']);
});

it('replaceMatches with sources compares and deletes only the matches one of those sources gives', function () {
    $a = factsTeam('Argentina');
    $b = factsTeam('France');
    $c = factsTeam('Croatia');
    $martj = factsMatch($a, $b, '2022-11-20');
    $open = factsMatch($a, $c, '2022-11-21', ['source' => FactSource::Openfootball, 'source_ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/1']);
    $pair = factsMatch($b, $c, '2022-11-22', [
        'source' => FactSource::Martj42, 'second_source' => FactSource::Openfootball, 'second_source_ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/2',
        'second_retrieved_at' => '2026-12-01', 'confirmation' => Confirmation::Confirmed,
    ]);
    factsWriter()->replaceMatches([$martj, $open, $pair], '2022-01-01', '2022-12-31');

    // Openfootball only: the martj42-only match stays; the pair and the openfootball match are the sources' to delete.
    expect(factsWriter()->replaceMatches([], '2022-01-01', '2022-12-31', [FactSource::Openfootball]))->toBe(['created' => 0, 'updated' => 0, 'deleted' => 2])
        ->and(FootballMatch::query()->pluck('played_on')->map(fn ($day) => $day->format('Y-m-d'))->all())->toBe(['2022-11-20']);

    // No source listed deletes nothing; every source (or null) deletes the rest.
    expect(factsWriter()->replaceMatches([], '2022-01-01', '2022-12-31', []))->toBe(['created' => 0, 'updated' => 0, 'deleted' => 0])
        ->and(factsWriter()->replaceMatches([], '2022-01-01', '2022-12-31'))->toBe(['created' => 0, 'updated' => 0, 'deleted' => 1]);
});

it('replaceMatches with sources adopts a stored match of another source in place when a wanted row is the same match', function () {
    $a = factsTeam('Argentina');
    $b = factsTeam('France');
    $c = factsTeam('Croatia');
    // A martj42-only match (out of scope for an openfootball-only sync) and one more of the same source that stays.
    $stored = factsMatch($a, $b, '2022-11-20');
    $other = factsMatch($a, $c, '2022-11-21');
    factsWriter()->replaceMatches([$stored, $other], '2022-01-01', '2022-12-31');
    $id = FootballMatch::query()->where('played_on', '2022-11-20')->value('id');
    factsWriter()->replaceGoals($id, [factsGoal($a, 'Someone', 10)]);

    // The openfootball snapshot has the same date and teams: the row is updated in place, never inserted twice.
    $wanted = factsMatch($a, $b, '2022-11-20', ['home_score' => 3, ...factsProvenance(['source' => FactSource::Openfootball, 'source_ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/1'])]);
    expect(factsWriter()->replaceMatches([$wanted], '2022-01-01', '2022-12-31', [FactSource::Openfootball]))->toBe(['created' => 0, 'updated' => 1, 'deleted' => 0])
        ->and(FootballMatch::query()->count())->toBe(2);

    // The wanted row's provenance replaces the stored one; goals stay; the match of no wanted row and no listed source stays.
    $adopted = FootballMatch::query()->findOrFail($id);
    expect($adopted->home_score)->toBe(3)
        ->and($adopted->source)->toBe(FactSource::Openfootball)
        ->and($adopted->second_source)->toBeNull()
        ->and($adopted->confirmation)->toBe(Confirmation::Single)
        ->and(Goal::query()->where('match_id', $id)->count())->toBe(1)
        ->and(FootballMatch::query()->where('played_on', '2022-11-21')->value('source'))->toBe(FactSource::Martj42);
});

it('replaceMatches refuses a row outside its dates or a match twice, before any write', function () {
    $a = factsTeam('Qatar');
    $b = factsTeam('Ecuador');

    expect(fn () => factsWriter()->replaceMatches([factsMatch($a, $b, '2023-01-05')], '2022-01-01', '2022-12-31'))
        ->toThrow(InvalidArgumentException::class, '2023-01-05')
        ->and(fn () => factsWriter()->replaceMatches([factsMatch($a, $b), factsMatch($a, $b)], '2022-01-01', '2022-12-31'))
        ->toThrow(InvalidArgumentException::class, 'twice')
        ->and(FootballMatch::query()->count())->toBe(0);
});

it('replaceMatches deletes the goals and the shootout of a match it deletes and keeps them on an update', function () {
    $a = factsTeam('Qatar');
    $b = factsTeam('Ecuador');
    $match = factsMatch($a, $b);
    factsWriter()->replaceMatches([$match], '2022-01-01', '2022-12-31');
    $id = FootballMatch::query()->value('id');
    factsWriter()->replaceGoals($id, [factsGoal($a, 'Enner Valencia', 16)]);
    factsWriter()->replaceShootouts([$id], [['match_id' => $id, 'winner_team_id' => $a->id, 'winner_team_kind' => EntityKind::NationalTeam, ...factsProvenance()]]);

    factsWriter()->replaceMatches([[...$match, 'home_score' => 3]], '2022-01-01', '2022-12-31');
    expect(Goal::query()->count())->toBe(1)
        ->and(Shootout::query()->count())->toBe(1);

    factsWriter()->replaceMatches([], '2022-01-01', '2022-12-31');
    expect(FootballMatch::query()->count())->toBe(0)
        ->and(Goal::query()->count())->toBe(0)
        ->and(Shootout::query()->count())->toBe(0);
});

it('replaceMatches refuses a person as team and leaves the rows as they were', function () {
    $a = factsTeam('Qatar');
    $person = factsWriter()->create(EntityKind::Person, 'Not A Team');
    factsWriter()->replaceMatches([factsMatch($a, factsTeam('Ecuador'), '2022-11-20')], '2022-01-01', '2022-12-31');

    expect(fn () => factsWriter()->replaceMatches([factsMatch($a, $person, '2022-11-21', ['away_team_kind' => EntityKind::Club])], '2022-01-01', '2022-12-31'))
        ->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and(FootballMatch::query()->count())->toBe(1);
});

// Goals

it('replaceGoals keeps matching goals as a multiset, deletes the rest and adds the missing ones', function () {
    $a = factsTeam('Qatar');
    $b = factsTeam('Ecuador');
    factsWriter()->replaceMatches([factsMatch($a, $b)], '2022-01-01', '2022-12-31');
    $matchId = FootballMatch::query()->value('id');
    $person = factsWriter()->create(EntityKind::Person, 'Enner Valencia');
    $penalty = factsGoal($b, 'Enner Valencia', 16, ['person_id' => $person->id, 'penalty' => true]);
    $header = factsGoal($b, 'Enner Valencia', 31, ['person_id' => $person->id]);
    $own = factsGoal($a, 'Someone Else', 45, ['stoppage' => 1, 'own_goal' => true]);

    expect(factsWriter()->replaceGoals($matchId, [$penalty, $header, $own, $own]))->toBe(['created' => 4, 'deleted' => 0]);
    $kept = Goal::query()->where('minute', 16)->value('id');

    expect(factsWrites(fn () => expect(factsWriter()->replaceGoals($matchId, [$own, $own, $header, $penalty]))
        ->toBe(['created' => 0, 'deleted' => 0])))->toBe([])
        ->and(factsWriter()->replaceGoals($matchId, [$penalty, $header, $own]))->toBe(['created' => 0, 'deleted' => 1])
        ->and(factsWriter()->replaceGoals($matchId, [$penalty, [...$header, 'minute' => 32], $own]))->toBe(['created' => 1, 'deleted' => 1])
        ->and(Goal::query()->where('minute', 16)->value('id'))->toBe($kept);

    $goals = Goal::query()->where('match_id', $matchId)->orderBy('minute')->get();
    expect($goals->map(fn (Goal $g) => [$g->minute, $g->stoppage, $g->penalty, $g->own_goal, $g->person_id, $g->scorer_name, $g->team_kind])->all())->toBe([
        [16, null, true, false, $person->id, 'Enner Valencia', EntityKind::NationalTeam],
        [32, null, false, false, $person->id, 'Enner Valencia', EntityKind::NationalTeam],
        [45, 1, false, true, null, 'Someone Else', EntityKind::NationalTeam],
    ])
        ->and(EntityWriter::goalKey(EntityWriter::goalRow($goals[0])))->toBe(EntityWriter::goalKey($penalty))
        ->and(factsWriter()->replaceGoals($matchId, []))->toBe(['created' => 0, 'deleted' => 3]);
});

it('replaceGoals changes a goal whose provenance changed', function () {
    $a = factsTeam('Qatar');
    $b = factsTeam('Ecuador');
    factsWriter()->replaceMatches([factsMatch($a, $b)], '2022-01-01', '2022-12-31');
    $matchId = FootballMatch::query()->value('id');
    $goal = factsGoal($b, 'Enner Valencia', 16);
    factsWriter()->replaceGoals($matchId, [$goal]);

    $confirmed = [...$goal, ...factsProvenance(['source' => FactSource::Openfootball, 'source_ref' => 'openfootball/worldcup.json@516d:2022/worldcup-full.json#/matches/0/goals2/0', 'second_source' => FactSource::Martj42, 'second_source_ref' => 'r', 'second_retrieved_at' => '2026-12-01', 'confirmation' => Confirmation::Confirmed])];

    expect(factsWriter()->replaceGoals($matchId, [$confirmed]))->toBe(['created' => 1, 'deleted' => 1])
        ->and(Goal::query()->sole()->confirmation)->toBe(Confirmation::Confirmed);
});

// Shootouts

it('replaceShootouts inserts, updates and deletes only what differs within the given matches', function () {
    $a = factsTeam('Argentina');
    $b = factsTeam('France');
    $c = factsTeam('Croatia');
    factsWriter()->replaceMatches([factsMatch($a, $b, '2022-12-18'), factsMatch($a, $c, '2022-12-09')], '2022-01-01', '2022-12-31');
    [$final, $quarter] = FootballMatch::query()->orderByDesc('played_on')->pluck('id')->all();
    $row = fn (int $matchId, Entity $winner, array $overrides = []) => [
        'match_id' => $matchId, 'winner_team_id' => $winner->id, 'winner_team_kind' => EntityKind::NationalTeam,
        'first_shooter_team_id' => null, 'first_shooter_team_kind' => null, ...factsProvenance(), ...$overrides,
    ];
    $finalRow = $row($final, $a, ['first_shooter_team_id' => $b->id, 'first_shooter_team_kind' => EntityKind::NationalTeam]);
    $quarterRow = $row($quarter, $a);

    expect(factsWriter()->replaceShootouts([$final, $quarter], [$finalRow, $quarterRow]))->toBe(['created' => 2, 'updated' => 0, 'deleted' => 0])
        ->and(factsWrites(fn () => expect(factsWriter()->replaceShootouts([$final, $quarter], [$quarterRow, $finalRow]))
            ->toBe(['created' => 0, 'updated' => 0, 'deleted' => 0])))->toBe([])
        ->and(factsWriter()->replaceShootouts([$final, $quarter], [$finalRow, $row($quarter, $c)]))->toBe(['created' => 0, 'updated' => 1, 'deleted' => 0])
        ->and(factsWriter()->replaceShootouts([$final], []))->toBe(['created' => 0, 'updated' => 0, 'deleted' => 1])
        ->and(Shootout::query()->sole()->match_id)->toBe($quarter);

    $stored = Shootout::query()->sole();
    expect($stored->winner_team_id)->toBe($c->id)
        ->and($stored->first_shooter_team_id)->toBeNull()
        ->and(EntityWriter::shootoutKey(EntityWriter::shootoutRow($stored)))->toBe(EntityWriter::shootoutKey($row($quarter, $c)));

    expect(fn () => factsWriter()->replaceShootouts([$final], [$quarterRow]))->toThrow(InvalidArgumentException::class, (string) $quarter);
});

// Team names

it('replaceTeamNames keeps the names of one team per name and range', function () {
    $germany = factsTeam('Germany');
    $other = factsTeam('Austria');
    $range = fn (string $name, ?string $from, ?string $to, array $overrides = []) => [
        'name' => $name,
        'valid_from_on' => $from !== null && mb_strlen($from) === 10 ? $from : null, 'valid_from_year' => $from !== null ? (int) mb_substr($from, 0, 4) : null,
        'valid_from_month' => $from !== null && mb_strlen($from) >= 7 ? (int) mb_substr($from, 5, 2) : null,
        'valid_from_precision' => $from === null ? null : [4 => DatePrecision::Year, 7 => DatePrecision::Month, 10 => DatePrecision::Day][mb_strlen($from)],
        'valid_to_on' => $to !== null && mb_strlen($to) === 10 ? $to : null, 'valid_to_year' => $to !== null ? (int) mb_substr($to, 0, 4) : null,
        'valid_to_month' => $to !== null && mb_strlen($to) >= 7 ? (int) mb_substr($to, 5, 2) : null,
        'valid_to_precision' => $to === null ? null : [4 => DatePrecision::Year, 7 => DatePrecision::Month, 10 => DatePrecision::Day][mb_strlen($to)],
        ...factsProvenance(['source' => FactSource::Wikidata, 'source_ref' => 'Q713750$a Q713750$b']), ...$overrides,
    ];
    $west = $range('West Germany', '1949-05-23', '1990-10-03');
    $years = $range('West Germany', '1949', '1990');
    $plain = $range('Deutschland', null, null);

    expect(factsWriter()->replaceTeamNames($germany->id, EntityKind::NationalTeam, [$west, $years, $plain]))->toBe(['created' => 3, 'updated' => 0, 'deleted' => 0])
        ->and(factsWrites(fn () => expect(factsWriter()->replaceTeamNames($germany->id, EntityKind::NationalTeam, [$plain, $years, $west]))
            ->toBe(['created' => 0, 'updated' => 0, 'deleted' => 0])))->toBe([])
        ->and(factsWriter()->replaceTeamNames($other->id, EntityKind::NationalTeam, [$west]))->toBe(['created' => 1, 'updated' => 0, 'deleted' => 0]);

    // The range as a year and as a day are two rows; a changed source ref updates one; a missing name is deleted.
    expect(factsWriter()->replaceTeamNames($germany->id, EntityKind::NationalTeam, [$west, $years, $plain]))->toBe(['created' => 0, 'updated' => 0, 'deleted' => 0]);
    $changed = [...$west, 'source_ref' => 'Q713750$c'];
    expect(factsWriter()->replaceTeamNames($germany->id, EntityKind::NationalTeam, [$changed, $years]))->toBe(['created' => 0, 'updated' => 1, 'deleted' => 1])
        ->and(TeamName::query()->where('team_id', $germany->id)->orderBy('id')->get()->map(fn (TeamName $t) => [
            $t->name, $t->valid_from_on?->format('Y-m-d'), $t->valid_from_year, $t->valid_from_precision, $t->valid_to_precision, $t->source_ref,
        ])->all())->toBe([
            ['West Germany', '1949-05-23', 1949, DatePrecision::Day, DatePrecision::Day, 'Q713750$c'],
            ['West Germany', null, 1949, DatePrecision::Year, DatePrecision::Year, 'Q713750$a Q713750$b'],
        ])
        ->and(TeamName::query()->where('team_id', $other->id)->count())->toBe(1);

    $stored = TeamName::query()->where('team_id', $germany->id)->orderBy('id')->first();
    expect($stored)->not->toBeNull()
        ->and(EntityWriter::teamNameKey(EntityWriter::teamNameRow($stored)))->toBe(EntityWriter::teamNameKey($changed));
});

// Edition teams, squads, honours

it('replaceEditionTeams, replaceSquads and replaceHonours change only what differs within an edition', function () {
    $edition = factsEdition();
    $other = factsEdition('2018 World Cup');
    $arg = factsTeam('Argentina');
    $fra = factsTeam('France');
    $messi = factsWriter()->create(EntityKind::Person, 'Lionel Messi');
    $mbappe = factsWriter()->create(EntityKind::Person, 'Kylian Mbappé');
    $team = fn (Entity $t, int $position, array $overrides = []) => [
        'team_id' => $t->id, 'team_kind' => EntityKind::NationalTeam, 'position' => $position, 'stage' => Stage::Final, 'played' => 7,
        'won' => 4, 'drawn' => 3, 'lost' => 0, 'goals_for' => 15, 'goals_against' => 8, 'points' => null, ...$overrides,
    ];
    $argRow = $team($arg, 1, factsProvenance(['source' => FactSource::Openfootball]));
    $fraRow = $team($fra, 2);   // provenance is nullable here

    expect(factsWriter()->replaceEditionTeams($edition->id, [$argRow, $fraRow]))->toBe(['created' => 2, 'updated' => 0, 'deleted' => 0])
        ->and(factsWrites(fn () => expect(factsWriter()->replaceEditionTeams($edition->id, [$fraRow, $argRow]))
            ->toBe(['created' => 0, 'updated' => 0, 'deleted' => 0])))->toBe([])
        ->and(factsWriter()->replaceEditionTeams($other->id, [$argRow]))->toBe(['created' => 1, 'updated' => 0, 'deleted' => 0])
        ->and(factsWriter()->replaceEditionTeams($edition->id, [[...$argRow, 'won' => 5], $fraRow]))->toBe(['created' => 0, 'updated' => 1, 'deleted' => 0]);

    $stored = EditionTeam::query()->where('edition_id', $edition->id)->where('team_id', $arg->id)->firstOrFail();
    expect($stored->won)->toBe(5)
        ->and($stored->source)->toBe(FactSource::Openfootball)
        ->and(EditionTeam::query()->where('team_id', $fra->id)->value('source'))->toBeNull()
        ->and(EntityWriter::editionTeamKey(EntityWriter::editionTeamRow($stored)))->toBe(EntityWriter::editionTeamKey([...$argRow, 'won' => 5]));

    $squad = fn (Entity $t, Entity $p, ?int $shirt, array $overrides = []) => [
        'team_id' => $t->id, 'team_kind' => EntityKind::NationalTeam, 'person_id' => $p->id, 'shirt_number' => $shirt, ...$overrides,
    ];
    $messiRow = $squad($arg, $messi, 10, factsProvenance(['source' => FactSource::Openfootball]));
    $mbappeRow = $squad($fra, $mbappe, 10);

    expect(factsWriter()->replaceSquads($edition->id, [$messiRow, $mbappeRow]))->toBe(['created' => 2, 'updated' => 0, 'deleted' => 0])
        ->and(factsWrites(fn () => expect(factsWriter()->replaceSquads($edition->id, [$mbappeRow, $messiRow]))
            ->toBe(['created' => 0, 'updated' => 0, 'deleted' => 0])))->toBe([])
        ->and(factsWriter()->replaceSquads($edition->id, [[...$messiRow, 'shirt_number' => 11], $mbappeRow]))->toBe(['created' => 0, 'updated' => 1, 'deleted' => 0]);

    $storedSquad = Squad::query()->where('person_id', $messi->id)->firstOrFail();
    expect($storedSquad->shirt_number)->toBe(11)
        ->and(EntityWriter::squadKey(EntityWriter::squadRow($storedSquad)))->toBe(EntityWriter::squadKey([...$messiRow, 'shirt_number' => 11]));

    // A team that leaves the edition takes its squad with it; the other edition and its teams are untouched.
    expect(factsWriter()->replaceEditionTeams($edition->id, [$argRow]))->toBe(['created' => 0, 'updated' => 1, 'deleted' => 1])
        ->and(Squad::query()->pluck('person_id')->all())->toBe([$messi->id])
        ->and(EditionTeam::query()->where('edition_id', $other->id)->count())->toBe(1);

    $honour = fn (Entity $winner, array $overrides = []) => ['winner_id' => $winner->id, ...$overrides];
    $argHonour = $honour($arg, factsProvenance(['source' => FactSource::Wikidata, 'source_ref' => 'Q1$a']));

    expect(factsWriter()->replaceHonours($edition->id, [$argHonour]))->toBe(['created' => 1, 'updated' => 0, 'deleted' => 0])
        ->and(factsWrites(fn () => expect(factsWriter()->replaceHonours($edition->id, [$argHonour]))
            ->toBe(['created' => 0, 'updated' => 0, 'deleted' => 0])))->toBe([])
        ->and(factsWriter()->replaceHonours($edition->id, [[...$argHonour, 'source_ref' => 'Q1$b']]))->toBe(['created' => 0, 'updated' => 1, 'deleted' => 0])
        ->and(factsWriter()->replaceHonours($edition->id, [$honour($fra)]))->toBe(['created' => 1, 'updated' => 0, 'deleted' => 1])
        ->and(Honour::query()->sole()->winner_id)->toBe($fra->id)
        ->and(EntityWriter::honourKey(EntityWriter::honourRow(Honour::query()->sole())))->toBe(EntityWriter::honourKey($honour($fra)));
});

// Provenance is required on the new fact tables

it('refuses a row without provenance on matches, goals, shootouts and team_names', function (string $table, string $column) {
    $a = factsTeam('Qatar');
    $b = factsTeam('Ecuador');
    factsWriter()->replaceMatches([factsMatch($a, $b)], '2022-01-01', '2022-12-31');
    $matchId = FootballMatch::query()->value('id');
    $provenance = ['source' => 'martj42', 'source_ref' => 'ref', 'retrieved_at' => '2026-12-01', 'confirmation' => 'single'];
    $base = match ($table) {
        'matches' => ['home_team_id' => $a->id, 'home_team_kind' => 'national_team', 'away_team_id' => $b->id, 'away_team_kind' => 'national_team', 'played_on' => '2022-12-01', 'home_score' => 1, 'away_score' => 0],
        'goals' => ['match_id' => $matchId, 'team_id' => $a->id, 'team_kind' => 'national_team', 'scorer_name' => 'X', 'penalty' => false, 'own_goal' => false],
        'shootouts' => ['match_id' => $matchId, 'winner_team_id' => $a->id, 'winner_team_kind' => 'national_team'],
        'team_names' => ['team_id' => $a->id, 'team_kind' => 'national_team', 'name' => 'X'],
    };

    expect(DB::table($table)->insert([...$base, ...$provenance, 'source_ref' => 'a']))->toBeTrue()
        ->and(fn () => DB::table($table)->insert([...$base, ...$provenance, $column => null]))
        ->toThrow(QueryException::class, "Column '$column' cannot be null")
        ->and(fn () => DB::table($table)->insert([...$base, ...array_diff_key($provenance, [$column => 1])]))
        ->toThrow(QueryException::class, "Field '$column' doesn't have a default value");
})->with(['matches', 'goals', 'shootouts', 'team_names'])->with(['source', 'source_ref', 'retrieved_at', 'confirmation']);

it('keeps the provenance nullable on spells, club_stadiums, honours, editions, edition_teams and squads', function (string $table) {
    $columns = collect(DB::select('SELECT column_name AS name, is_nullable AS nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$table]))
        ->pluck('nullable', 'name');

    foreach (['source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation'] as $column) {
        expect($columns[$column] ?? null)->toBe('YES');
    }
})->with(['spells', 'club_stadiums', 'honours', 'editions', 'edition_teams', 'squads']);

// Spells and club stadiums with the new columns

it('replaceSpells stores precision, league apps and goals and provenance, and changes a spell when one of them changes', function () {
    $writer = factsWriter();
    $person = $writer->create(EntityKind::Person, 'Lionel Messi');
    $barca = $writer->create(EntityKind::Club, 'FC Barcelona');
    $argentina = factsTeam('Argentina');
    $spell = [
        'team_id' => $barca->id, 'team_kind' => EntityKind::Club, 'started_on' => null, 'ended_on' => null, 'started_year' => 2004, 'ended_year' => 2021, 'is_loan' => false,
        'started_month' => null, 'started_precision' => DatePrecision::Year, 'ended_month' => null, 'ended_precision' => DatePrecision::Year,
        'league_apps' => 520, 'league_goals' => 474,
        'source' => FactSource::Wikidata, 'source_ref' => 'Q615$1', 'retrieved_at' => '2026-12-01', 'confirmation' => Confirmation::Single,
    ];
    $caps = [...$spell, 'team_id' => $argentina->id, 'team_kind' => EntityKind::NationalTeam, 'started_on' => '2005-08-17', 'started_month' => 8, 'started_precision' => DatePrecision::Day, 'league_apps' => 180, 'league_goals' => 106, 'source_ref' => 'Q615$2'];

    expect($writer->replaceSpells($person->id, [$spell, $caps]))->toBe(['created' => 2, 'deleted' => 0])
        ->and(factsWrites(fn () => expect($writer->replaceSpells($person->id, [$caps, $spell]))->toBe(['created' => 0, 'deleted' => 0])))->toBe([]);

    $stored = Spell::query()->where('person_id', $person->id)->where('team_id', $barca->id)->sole();
    expect($stored->started_precision)->toBe(DatePrecision::Year)
        ->and($stored->started_on)->toBeNull()
        ->and($stored->league_apps)->toBe(520)
        ->and($stored->league_goals)->toBe(474)
        ->and($stored->source)->toBe(FactSource::Wikidata)
        ->and($stored->source_ref)->toBe('Q615$1')
        ->and($stored->retrieved_at?->format('Y-m-d'))->toBe('2026-12-01')
        ->and($stored->confirmation)->toBe(Confirmation::Single)
        ->and(EntityWriter::spellKey(EntityWriter::spellRow($stored)))->toBe(EntityWriter::spellKey($spell));

    expect($writer->replaceSpells($person->id, [[...$spell, 'league_apps' => 521], $caps]))->toBe(['created' => 1, 'deleted' => 1])
        ->and($writer->replaceSpells($person->id, [[...$spell, 'league_apps' => 521], [...$caps, 'confirmation' => Confirmation::Confirmed]]))->toBe(['created' => 1, 'deleted' => 1])
        ->and($writer->replaceSpells($person->id, [[...$spell, 'league_apps' => 521], [...$caps, 'confirmation' => Confirmation::Confirmed]]))->toBe(['created' => 0, 'deleted' => 0]);
});

it('treats a spell row without the new columns as one with all of them null', function () {
    $writer = factsWriter();
    $person = $writer->create(EntityKind::Person, 'Lionel Messi');
    $barca = $writer->create(EntityKind::Club, 'FC Barcelona');
    $old = ['team_id' => $barca->id, 'team_kind' => EntityKind::Club, 'started_on' => '2004-10-16', 'ended_on' => null, 'started_year' => 2004, 'ended_year' => null, 'is_loan' => false];
    $full = [...$old, 'started_month' => null, 'started_precision' => null, 'ended_month' => null, 'ended_precision' => null, 'league_apps' => null, 'league_goals' => null,
        'source' => null, 'source_ref' => null, 'retrieved_at' => null, 'second_source' => null, 'second_source_ref' => null, 'second_retrieved_at' => null, 'confirmation' => null];

    expect(EntityWriter::spellKey($old))->toBe(EntityWriter::spellKey($full))
        ->and($writer->replaceSpells($person->id, [$old]))->toBe(['created' => 1, 'deleted' => 0])
        ->and($writer->replaceSpells($person->id, [$full]))->toBe(['created' => 0, 'deleted' => 0])
        ->and(Spell::query()->where('person_id', $person->id)->sole()->only(['started_precision', 'league_apps', 'source', 'confirmation']))
        ->toBe(['started_precision' => null, 'league_apps' => null, 'source' => null, 'confirmation' => null]);
});

it('replaceClubStadiums stores provenance and changes a row when it changes', function () {
    $writer = factsWriter();
    $club = $writer->create(EntityKind::Club, 'Arsenal F.C.');
    $emirates = $writer->create(EntityKind::Stadium, 'Emirates Stadium');
    $row = ['stadium_id' => $emirates->id, 'from_year' => 2006, 'to_year' => null];
    $sourced = [...$row, ...factsProvenance(['source' => FactSource::Wikidata, 'source_ref' => 'Q9617$x'])];

    expect(EntityWriter::clubStadiumKey($row))->not->toBe(EntityWriter::clubStadiumKey($sourced))
        ->and($writer->replaceClubStadiums($club->id, [$row]))->toBe(['created' => 1, 'deleted' => 0])
        ->and($writer->replaceClubStadiums($club->id, [$sourced]))->toBe(['created' => 1, 'deleted' => 1])
        ->and(factsWrites(fn () => expect($writer->replaceClubStadiums($club->id, [$sourced]))->toBe(['created' => 0, 'deleted' => 0])))->toBe([]);

    $stored = ClubStadium::query()->where('club_id', $club->id)->sole();
    expect($stored->source)->toBe(FactSource::Wikidata)
        ->and($stored->source_ref)->toBe('Q9617$x')
        ->and(EntityWriter::clubStadiumRow($stored))->toBe([
            'stadium_id' => $emirates->id, 'from_year' => 2006, 'to_year' => null, 'source' => FactSource::Wikidata, 'source_ref' => 'Q9617$x',
            'retrieved_at' => '2026-12-01', 'second_source' => null, 'second_source_ref' => null, 'second_retrieved_at' => null, 'confirmation' => Confirmation::Single,
        ]);
});

it('stores the precision of an edition and of a person through the child columns', function () {
    $competition = factsWriter()->create(EntityKind::Competition, 'Precision League', ['type' => CompetitionType::League]);
    $person = factsWriter()->syncCatalogue(EntityKind::Person, 'Q615', 'Lionel Messi', ['born_on' => null, 'born_year' => 1987, 'born_month' => null, 'born_precision' => DatePrecision::Year], false);
    $edition = factsWriter()->syncCatalogue(EntityKind::Edition, 'Q1', '2099 Precision League', [
        'competition_id' => $competition->id, 'season' => '2099', 'started_year' => 2099, 'started_month' => null, 'started_precision' => DatePrecision::Year,
    ], false);

    $born = DB::table('people')->where('entity_id', $person->id)->first();
    $started = DB::table('editions')->where('entity_id', $edition->id)->first();
    expect([$born?->born_on, $born?->born_year, $born?->born_month, $born?->born_precision])->toBe([null, 1987, null, 'year'])
        ->and([$started?->started_on, $started?->started_year, $started?->started_precision])->toBe([null, 2099, 'year']);
});

it('syncCatalogue stores the sitelinks, with keepName too, and a write that gives none leaves them', function () {
    $stored = fn (Entity $entity) => Entity::query()->findOrFail($entity->id)->sitelinks;

    $club = factsWriter()->syncCatalogue(EntityKind::Club, 'Q9617', 'Arsenal F.C.', [], false, 12);
    expect($stored($club))->toBe(12);

    // Neither the pack sync (syncByQid) nor a call without a count clears it.
    factsWriter()->syncByQid(EntityKind::Club, 'Q9617', 'Arsenal', []);
    factsWriter()->syncCatalogue(EntityKind::Club, 'Q9617', 'Arsenal', [], true);
    expect($stored($club))->toBe(12);

    factsWriter()->syncCatalogue(EntityKind::Club, 'Q9617', 'Arsenal F.C.', [], true, 0);
    expect($stored($club))->toBe(0)
        ->and(factsWrites(fn () => factsWriter()->syncCatalogue(EntityKind::Club, 'Q9617', 'Arsenal', [], true, 0)))->toBe([]);

    expect($stored(factsWriter()->syncCatalogue(EntityKind::Club, 'Q9616', 'Chelsea F.C.', [], false)))->toBeNull();
});
