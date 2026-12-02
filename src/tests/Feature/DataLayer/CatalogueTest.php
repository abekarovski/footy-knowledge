<?php

use App\Catalogue\EntityWriter;
use App\Enums\AliasType;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\SpellRole;
use App\Enums\TeamGender;
use App\Models\Club;
use App\Models\Edition;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\Person;
use App\Models\Puzzle;
use App\Models\Spell;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function writer(): EntityWriter
{
    return app(EntityWriter::class);
}

it('creates the entity, its child row and its name alias together', function () {
    $zidane = writer()->create(EntityKind::Person, 'Zinedine Zidane', ['foot' => 'right'], ['zizou', ['alias' => 'Zidane', 'type' => AliasType::Short], 'ZINEDINE  zidane!']);

    expect($zidane->details())->toBeInstanceOf(Person::class)
        ->and($zidane->details()?->getAttribute('foot'))->toBe('right')
        ->and(DB::table('people')->where('entity_id', $zidane->id)->value('kind'))->toBe('person')
        ->and($zidane->aliases()->orderBy('id')->get()->map(fn (EntityAlias $a) => [$a->alias, $a->alias_norm, $a->type])->all())->toBe([
            ['Zinedine Zidane', 'zinedine zidane', AliasType::Name],
            ['zizou', 'zizou', AliasType::Nickname],
            ['Zidane', 'zidane', AliasType::Short],
        ]);
});

it('leaves no rows when any insert of the entity fails', function () {
    expect(fn () => writer()->create(EntityKind::Person, 'Nobody', ['nation_id' => 999_999]))
        ->toThrow(QueryException::class, 'foreign key constraint fails');

    expect(Entity::query()->count())->toBe(0)
        ->and(Person::query()->count())->toBe(0)
        ->and(EntityAlias::query()->count())->toBe(0);
});

it('finds an existing entity and merges new aliases into it', function () {
    $first = writer()->findOrCreate(EntityKind::Person, 'Antoine Griezmann');
    $again = writer()->findOrCreate(EntityKind::Person, 'Antoine Griezmann', aliases: ['griezmann', 'Antoine Griezmann']);

    expect($again->id)->toBe($first->id)
        ->and(Entity::query()->count())->toBe(1)
        ->and($again->aliases()->pluck('alias_norm')->sort()->values()->all())->toBe(['antoine griezmann', 'griezmann']);
});

it('refuses a child row that points at an entity of another kind', function () {
    $ajax = writer()->create(EntityKind::Club, 'Ajax');

    expect(fn () => DB::table('people')->insert(['entity_id' => $ajax->id]))
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses to delete an entity that has a child row', function () {
    $ajax = writer()->create(EntityKind::Club, 'Ajax');

    expect(fn () => DB::table('entities')->where('id', $ajax->id)->delete())
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses to delete an entity that has an alias', function () {
    // Bare entity without a child row, so only the alias holds it.
    $entity = Entity::query()->create(['kind' => EntityKind::Club, 'name' => 'Ajax']);
    EntityAlias::query()->create(['entity_id' => $entity->id, 'alias' => 'Ajax', 'alias_norm' => 'ajax', 'type' => AliasType::Name]);

    expect(fn () => DB::table('entities')->where('id', $entity->id)->delete())
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses to delete an entity a puzzle uses', function () {
    $entity = Entity::query()->create(['kind' => EntityKind::Person, 'name' => 'Zinedine Zidane']);
    Puzzle::query()->create([
        'game' => Game::StepByStep, 'source' => PuzzleSource::Authored,
        'content' => ['steps' => array_fill(0, 7, 'clue')],
        'solution' => ['answer' => ['text' => 'Zinedine Zidane', 'entity_id' => $entity->id], 'extra_aliases' => []],
    ]);

    expect(DB::table('puzzle_entities')->where('entity_id', $entity->id)->count())->toBe(1)
        ->and(fn () => DB::table('entities')->where('id', $entity->id)->delete())
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses to delete a person who has a spell', function () {
    $person = writer()->create(EntityKind::Person, 'Luka Modrić');
    $club = writer()->create(EntityKind::Club, 'Tottenham');
    Spell::query()->create(['person_id' => $person->id, 'team_id' => $club->id, 'team_kind' => EntityKind::Club, 'role' => SpellRole::Player]);

    expect(fn () => DB::table('people')->where('entity_id', $person->id)->delete())
        ->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and(Club::query()->count())->toBe(1);
});

it('creates an edition entity with its child row, name alias and the years of its season', function () {
    $league = writer()->create(EntityKind::Competition, 'Premier League', ['type' => CompetitionType::League]);
    $england = writer()->create(EntityKind::Nation, 'England');

    $edition = writer()->create(EntityKind::Edition, '1999-00 Premier League', [
        'competition_id' => $league->id, 'season' => '1999-00', 'host_nation_id' => $england->id,
        'started_on' => '1999-08-07', 'ended_on' => '2000-05-14',
    ]);

    $details = $edition->details();
    expect($details)->toBeInstanceOf(Edition::class)
        ->and(DB::table('editions')->where('entity_id', $edition->id)->value('kind'))->toBe('edition')
        ->and($details?->getAttribute('first_year'))->toBe(1999)
        ->and($details?->getAttribute('last_year'))->toBe(2000)
        ->and($details?->getAttribute('started_on')?->format('Y-m-d'))->toBe('1999-08-07')
        ->and(Edition::query()->findOrFail($edition->id)->competition?->entity_id)->toBe($league->id)
        ->and(Edition::query()->findOrFail($edition->id)->hostNation?->entity_id)->toBe($england->id)
        ->and($edition->aliases()->pluck('alias')->all())->toBe(['1999-00 Premier League']);

    // A new season moves the years with it.
    $details?->update(['season' => '2003']);
    expect(Edition::query()->findOrFail($edition->id)->only(['first_year', 'last_year']))->toBe(['first_year' => 2003, 'last_year' => 2003]);
});

it('refuses an edition whose season it cannot read', function () {
    $league = writer()->create(EntityKind::Competition, 'Premier League', ['type' => CompetitionType::League]);

    expect(fn () => writer()->create(EntityKind::Edition, 'Premier League 2022/23', ['competition_id' => $league->id, 'season' => '2022/23']))
        ->toThrow(InvalidArgumentException::class)
        ->and(Edition::query()->count())->toBe(0);
});

// matches, goals, shootouts and team_names name teams through the (team_id, team_kind) pair like spells: a club or a
// national team, never any other entity.

/** @return array<string, mixed> the provenance columns every new fact table requires */
function schemaProvenance(): array
{
    return ['source' => 'martj42', 'source_ref' => 'martj42/international_results@ca84241:results.csv#L2', 'retrieved_at' => '2026-12-01', 'confirmation' => 'single'];
}

/**
 * A row of $table (matches, goals, shootouts, team_names) whose team column $column is ($teamId, $teamKind); every
 * other team of the row is $other (a national team).
 *
 * @return array<string, mixed>
 */
function schemaTeamRow(string $table, string $column, int $teamId, string $teamKind, int $other, int $matchId): array
{
    $at = fn (string $prefix, int $id, string $kind) => [$prefix.'_team_id' => $id, $prefix.'_team_kind' => $kind];
    $pick = fn (string $name, string $prefix) => $column === $name ? $at($prefix, $teamId, $teamKind) : $at($prefix, $other, 'national_team');

    return match ($table) {
        'matches' => [
            ...$pick('home', 'home'), ...$pick('away', 'away'),
            'played_on' => '2022-11-20', 'home_score' => 0, 'away_score' => 0, ...schemaProvenance(),
        ],
        'goals' => ['match_id' => $matchId, 'team_id' => $teamId, 'team_kind' => $teamKind, 'scorer_name' => 'Someone', 'penalty' => false, 'own_goal' => false, ...schemaProvenance()],
        'shootouts' => [
            'match_id' => $matchId, ...$at('winner', ...($column === 'winner' ? [$teamId, $teamKind] : [$other, 'national_team'])),
            ...($column === 'first_shooter' ? $at('first_shooter', $teamId, $teamKind) : []), ...schemaProvenance(),
        ],
        'team_names' => ['team_id' => $teamId, 'team_kind' => $teamKind, 'name' => 'Name', ...schemaProvenance()],
    };
}

/** The match every goals and shootouts row of the schema tests belongs to. */
function schemaMatch(Entity $home, Entity $away): int
{
    return DB::table('matches')->insertGetId([
        'home_team_id' => $home->id, 'home_team_kind' => 'national_team', 'away_team_id' => $away->id, 'away_team_kind' => 'national_team',
        'played_on' => '2022-11-21', 'home_score' => 1, 'away_score' => 0, ...schemaProvenance(),
    ]);
}

dataset('team columns', [
    'matches home' => ['matches', 'home'],
    'matches away' => ['matches', 'away'],
    'goals' => ['goals', 'team'],
    'shootouts winner' => ['shootouts', 'winner'],
    'shootouts first shooter' => ['shootouts', 'first_shooter'],
    'team_names' => ['team_names', 'team'],
]);

it('refuses a person as team on matches, goals, shootouts and team_names', function (string $table, string $column, string $label) {
    $home = writer()->create(EntityKind::NationalTeam, 'Home XI', ['gender' => TeamGender::Men]);
    $away = writer()->create(EntityKind::NationalTeam, 'Away XI', ['gender' => TeamGender::Men]);
    $person = writer()->create(EntityKind::Person, 'Not A Team');
    $matchId = schemaMatch($home, $away);

    // With its true kind the team_kinds FK fails; labelled as a team kind the composite FK to entities(id, kind).
    $row = schemaTeamRow($table, $column, $person->id, $label === 'true kind' ? 'person' : $label, $home->id, $matchId);

    expect(fn () => DB::table($table)->insert($row))->toThrow(QueryException::class, 'foreign key constraint fails');
})->with('team columns')->with(['true kind', 'club', 'national_team']);

it('accepts a club and a national team on matches, goals, shootouts and team_names', function (string $table, string $column) {
    $home = writer()->create(EntityKind::NationalTeam, 'Home XI', ['gender' => TeamGender::Men]);
    $away = writer()->create(EntityKind::NationalTeam, 'Away XI', ['gender' => TeamGender::Men]);
    $club = writer()->create(EntityKind::Club, 'Some Club');
    $matchId = schemaMatch($home, $away);

    foreach ([[$club, 'club'], [$away, 'national_team']] as $i => [$team, $kind]) {
        $row = schemaTeamRow($table, $column, $team->id, $kind, $home->id, $matchId);
        // Another day, name or match each time, so the unique keys don't refuse the second row.
        if ($table === 'matches') {
            $row['played_on'] = '2022-12-0'.($i + 1);
        } elseif ($table === 'team_names') {
            $row['name'] = "Name $i";
        } elseif ($table === 'shootouts') {
            $row['match_id'] = schemaMatch($home, writer()->create(EntityKind::NationalTeam, "Away $i", ['gender' => TeamGender::Men]));
        }
        DB::table($table)->insert($row);
    }

    expect(DB::table($table)->count())->toBe($table === 'matches' ? 3 : 2);
})->with('team columns');

it('refuses a shootout without a winner team and two shootouts for one match', function () {
    $home = writer()->create(EntityKind::NationalTeam, 'Home XI', ['gender' => TeamGender::Men]);
    $away = writer()->create(EntityKind::NationalTeam, 'Away XI', ['gender' => TeamGender::Men]);
    $matchId = schemaMatch($home, $away);
    $row = schemaTeamRow('shootouts', 'winner', $home->id, 'national_team', $away->id, $matchId);

    DB::table('shootouts')->insert($row);

    expect(fn () => DB::table('shootouts')->insert($row))->toThrow(QueryException::class, 'Duplicate entry');

    $second = schemaMatch($away, $home);
    $without = array_diff_key($row, ['winner_team_id' => 1, 'winner_team_kind' => 1]);
    expect(fn () => DB::table('shootouts')->insert([...$without, 'match_id' => $second]))
        ->toThrow(QueryException::class, "Field 'winner_team_id' doesn't have a default value");
});

it('refuses the same match twice on one day between the same teams', function () {
    $home = writer()->create(EntityKind::NationalTeam, 'Home XI', ['gender' => TeamGender::Men]);
    $away = writer()->create(EntityKind::NationalTeam, 'Away XI', ['gender' => TeamGender::Men]);
    schemaMatch($home, $away);

    expect(fn () => schemaMatch($home, $away))->toThrow(QueryException::class, 'Duplicate entry');
    // The reverse fixture is another match.
    expect(schemaMatch($away, $home))->toBeInt();
});

it('derives the year, month and precision of played_on and never stores a match without a day', function () {
    $home = writer()->create(EntityKind::NationalTeam, 'Home XI', ['gender' => TeamGender::Men]);
    $away = writer()->create(EntityKind::NationalTeam, 'Away XI', ['gender' => TeamGender::Men]);
    $id = schemaMatch($home, $away);

    $row = DB::table('matches')->where('id', $id)->first();
    expect($row?->played_year)->toBe(2022)
        ->and($row?->played_month)->toBe(11)
        ->and($row?->played_precision)->toBe('day');

    $without = [
        'home_team_id' => $home->id, 'home_team_kind' => 'national_team', 'away_team_id' => $away->id, 'away_team_kind' => 'national_team',
        'played_on' => null, 'home_score' => 1, 'away_score' => 0, ...schemaProvenance(),
    ];
    expect(fn () => DB::table('matches')->insert($without))->toThrow(QueryException::class, "Column 'played_on' cannot be null");
});

it('deletes the goals and the shootout of a deleted match', function () {
    $home = writer()->create(EntityKind::NationalTeam, 'Home XI', ['gender' => TeamGender::Men]);
    $away = writer()->create(EntityKind::NationalTeam, 'Away XI', ['gender' => TeamGender::Men]);
    $matchId = schemaMatch($home, $away);
    DB::table('goals')->insert(schemaTeamRow('goals', 'team', $home->id, 'national_team', $away->id, $matchId));
    DB::table('shootouts')->insert(schemaTeamRow('shootouts', 'winner', $home->id, 'national_team', $away->id, $matchId));

    DB::table('matches')->where('id', $matchId)->delete();

    expect(DB::table('goals')->count())->toBe(0)
        ->and(DB::table('shootouts')->count())->toBe(0);
});

it('refuses a goal whose scorer is not a person', function () {
    $home = writer()->create(EntityKind::NationalTeam, 'Home XI', ['gender' => TeamGender::Men]);
    $away = writer()->create(EntityKind::NationalTeam, 'Away XI', ['gender' => TeamGender::Men]);
    $club = writer()->create(EntityKind::Club, 'Some Club');
    $matchId = schemaMatch($home, $away);
    $row = schemaTeamRow('goals', 'team', $home->id, 'national_team', $away->id, $matchId);

    expect(fn () => DB::table('goals')->insert([...$row, 'person_id' => $club->id]))
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

// team_names: one row per team, name and range. The range of a year-precision end is its year, never a day.

/** @return array<string, mixed> */
function schemaTeamName(int $teamId, string $name, ?string $from = null, ?string $to = null): array
{
    $parts = function (string $prefix, ?string $date): array {
        $precision = $date === null ? null : match (mb_strlen($date)) {
            4 => 'year', 7 => 'month', default => 'day',
        };

        return [
            "{$prefix}_on" => $precision === 'day' ? $date : null,
            "{$prefix}_year" => $date === null ? null : (int) mb_substr($date, 0, 4),
            "{$prefix}_month" => in_array($precision, ['month', 'day'], true) ? (int) mb_substr((string) $date, 5, 2) : null,
            "{$prefix}_precision" => $precision,
        ];
    };

    return [
        'team_id' => $teamId, 'team_kind' => 'national_team', 'name' => $name,
        ...$parts('valid_from', $from), ...$parts('valid_to', $to), ...schemaProvenance(),
    ];
}

it('keeps one team name per team, name and range', function () {
    $germany = writer()->create(EntityKind::NationalTeam, 'Germany', ['gender' => TeamGender::Men]);
    $other = writer()->create(EntityKind::NationalTeam, 'Austria', ['gender' => TeamGender::Men]);

    DB::table('team_names')->insert(schemaTeamName($germany->id, 'West Germany', '1949-05-23', '1990-10-03'));

    expect(fn () => DB::table('team_names')->insert(schemaTeamName($germany->id, 'West Germany', '1949-05-23', '1990-10-03')))
        ->toThrow(QueryException::class, 'Duplicate entry');

    // Another end, another start, no range, another name or another team is another row.
    DB::table('team_names')->insert(schemaTeamName($germany->id, 'West Germany', '1949-05-23', '1990-10-04'));
    DB::table('team_names')->insert(schemaTeamName($germany->id, 'West Germany', '1949-05-24', '1990-10-03'));
    DB::table('team_names')->insert(schemaTeamName($germany->id, 'West Germany'));
    DB::table('team_names')->insert(schemaTeamName($germany->id, 'Germany FR', '1949-05-23', '1990-10-03'));
    DB::table('team_names')->insert(schemaTeamName($other->id, 'West Germany', '1949-05-23', '1990-10-03'));

    expect(DB::table('team_names')->count())->toBe(6)
        ->and(fn () => DB::table('team_names')->insert(schemaTeamName($germany->id, 'West Germany')))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('keeps a team name with year-precision ends unique per range and apart from the same year as a day', function () {
    $team = writer()->create(EntityKind::NationalTeam, 'Zaire', ['gender' => TeamGender::Men]);

    DB::table('team_names')->insert(schemaTeamName($team->id, 'Zaire', '1971', '1997'));

    expect(fn () => DB::table('team_names')->insert(schemaTeamName($team->id, 'Zaire', '1971', '1997')))
        ->toThrow(QueryException::class, 'Duplicate entry');

    // 1971 as a year, as a month and as 1971-01-01 are three different facts; none is widened to another.
    DB::table('team_names')->insert(schemaTeamName($team->id, 'Zaire', '1971-01', '1997'));
    DB::table('team_names')->insert(schemaTeamName($team->id, 'Zaire', '1971-01-01', '1997'));
    DB::table('team_names')->insert(schemaTeamName($team->id, 'Zaire', '1971', '1997-05'));

    $rows = DB::table('team_names')->where('team_id', $team->id)->orderBy('id')->get();
    expect($rows)->toHaveCount(4)
        ->and($rows[0]->valid_from_on)->toBeNull()
        ->and($rows[0]->valid_from_precision)->toBe('year')
        ->and($rows[2]->valid_from_on)->toBe('1971-01-01')
        ->and($rows[2]->valid_from_precision)->toBe('day')
        ->and(fn () => DB::table('team_names')->insert(schemaTeamName($team->id, 'Zaire', '1971-01', '1997')))
        ->toThrow(QueryException::class, 'Duplicate entry');
});
