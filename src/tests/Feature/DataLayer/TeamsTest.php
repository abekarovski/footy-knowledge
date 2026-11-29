<?php

use App\Catalogue\EntityWriter;
use App\Enums\AliasType;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\SpellRole;
use App\Enums\Stage;
use App\Enums\TeamGender;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\NationalTeam;
use App\Models\Spell;
use App\Models\Squad;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// Every table that names a team (spells, edition_teams, squads) takes a club or a national team through the
// (team_id, team_kind) pair: team_kind references team_kinds, (team_id, team_kind) references entities(id, kind).

/** An entity of any kind with the child columns its table needs. */
function teamsEntity(EntityKind $kind, string $name): Entity
{
    $writer = app(EntityWriter::class);

    return match ($kind) {
        EntityKind::Competition => $writer->create($kind, $name, ['type' => CompetitionType::Cup]),
        EntityKind::Edition => $writer->create($kind, $name, [
            'competition_id' => teamsEntity(EntityKind::Competition, "$name Cup")->id, 'season' => '2022',
        ]),
        EntityKind::NationalTeam => $writer->create($kind, $name, ['gender' => TeamGender::Men]),
        default => $writer->create($kind, $name),
    };
}

/**
 * A row of $table whose team is ($teamId, $teamKind); squads rows are for $context['person'] in $context['edition'].
 *
 * @param  array{person: int, edition: int}  $context
 * @return array<string, mixed>
 */
function teamRow(string $table, int $teamId, string $teamKind, array $context): array
{
    return match ($table) {
        'spells' => ['person_id' => $context['person'], 'team_id' => $teamId, 'team_kind' => $teamKind, 'role' => SpellRole::Player->value],
        'edition_teams' => ['edition_id' => $context['edition'], 'team_id' => $teamId, 'team_kind' => $teamKind],
        'squads' => ['edition_id' => $context['edition'], 'team_id' => $teamId, 'team_kind' => $teamKind, 'person_id' => $context['person']],
    };
}

/** @return array{person: int, edition: int} */
function teamsContext(): array
{
    return ['person' => teamsEntity(EntityKind::Person, 'Squad Player')->id, 'edition' => teamsEntity(EntityKind::Edition, '2022 Teams')->id];
}

it('holds exactly the team kinds club and national_team', function () {
    expect(DB::table('team_kinds')->orderBy('kind')->pluck('kind')->all())->toBe(['club', 'national_team']);
});

it('refuses a team that is neither a club nor a national team', function (string $table, EntityKind $kind, string $label) {
    $context = teamsContext();
    $entity = teamsEntity($kind, 'Not A Team');

    // With its true kind the team_kinds FK fails, labelled as a team kind the composite FK to entities(id, kind).
    expect(fn () => DB::table($table)->insert(teamRow($table, $entity->id, $label === 'true kind' ? $kind->value : $label, $context)))
        ->toThrow(QueryException::class, 'foreign key constraint fails');
})->with(['spells', 'edition_teams', 'squads'])
    ->with([EntityKind::Person, EntityKind::Nation, EntityKind::Stadium, EntityKind::Competition, EntityKind::Edition])
    ->with(['true kind', 'club', 'national_team']);

it('accepts a club and a national team on spells, edition_teams and squads', function () {
    $context = teamsContext();
    $club = teamsEntity(EntityKind::Club, 'Team Club');
    $team = teamsEntity(EntityKind::NationalTeam, 'Team Nation');

    foreach (['spells', 'edition_teams', 'squads'] as $table) {
        DB::table($table)->insert(teamRow($table, $club->id, 'club', $context));
        DB::table($table)->insert(teamRow($table, $team->id, 'national_team', $context));
    }

    expect(DB::table('spells')->count())->toBe(2)
        ->and(DB::table('edition_teams')->count())->toBe(2)
        ->and(DB::table('squads')->count())->toBe(2);
});

it('refuses a squad whose team is not one of the edition\'s teams', function () {
    $context = teamsContext();
    $club = teamsEntity(EntityKind::Club, 'Team Club');

    expect(fn () => DB::table('squads')->insert(teamRow('squads', $club->id, 'club', $context)))
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses a team twice in one edition', function () {
    $context = teamsContext();
    $club = teamsEntity(EntityKind::Club, 'Team Club');
    DB::table('edition_teams')->insert(teamRow('edition_teams', $club->id, 'club', $context));

    expect(fn () => DB::table('edition_teams')->insert(teamRow('edition_teams', $club->id, 'club', $context)))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('refuses a national_teams row for an entity of another kind', function () {
    $club = teamsEntity(EntityKind::Club, 'Team Club');

    expect(fn () => DB::table('national_teams')->insert(['entity_id' => $club->id, 'gender' => TeamGender::Men->value]))
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('creates a national team with its child row and name alias', function () {
    $spain = teamsEntity(EntityKind::Nation, 'Spain');

    $team = app(EntityWriter::class)->create(EntityKind::NationalTeam, 'Spain national football team', [
        'nation_id' => $spain->id, 'gender' => TeamGender::Men,
    ]);

    $details = $team->details();
    expect($details)->toBeInstanceOf(NationalTeam::class)
        ->and($details?->getAttribute('gender'))->toBe(TeamGender::Men)
        ->and($details?->getAttribute('nation_id'))->toBe($spain->id)
        ->and(NationalTeam::query()->findOrFail($team->id)->nation?->entity_id)->toBe($spain->id)
        ->and(DB::table('national_teams')->where('entity_id', $team->id)->value('kind'))->toBe('national_team')
        ->and($team->aliases()->get()->map(fn (EntityAlias $a) => [$a->alias, $a->type])->all())
        ->toBe([['Spain national football team', AliasType::Name]]);
});

it('casts team_kind and reads the team of a spell, an edition team and a squad', function () {
    $context = teamsContext();
    $team = teamsEntity(EntityKind::NationalTeam, 'Team Nation');

    $spell = Spell::query()->create(['person_id' => $context['person'], 'team_id' => $team->id, 'team_kind' => EntityKind::NationalTeam, 'role' => SpellRole::Player]);
    $editionTeam = EditionTeam::query()->create([
        'edition_id' => $context['edition'], 'team_id' => $team->id, 'team_kind' => EntityKind::NationalTeam,
        'position' => 1, 'stage' => Stage::Final, 'played' => 7, 'won' => 5, 'drawn' => 1, 'lost' => 1,
        'goals_for' => 15, 'goals_against' => 8, 'points' => 16,
    ]);
    $squad = Squad::query()->create([
        'edition_id' => $context['edition'], 'team_id' => $team->id, 'team_kind' => EntityKind::NationalTeam,
        'person_id' => $context['person'], 'shirt_number' => 10,
    ]);

    $spell = Spell::query()->findOrFail($spell->id);
    $editionTeam = EditionTeam::query()->findOrFail($editionTeam->id);
    $squad = Squad::query()->findOrFail($squad->id);
    expect($spell->team_kind)->toBe(EntityKind::NationalTeam)
        ->and($spell->team?->id)->toBe($team->id)
        ->and($editionTeam->team_kind)->toBe(EntityKind::NationalTeam)
        ->and($editionTeam->stage)->toBe(Stage::Final)
        ->and($editionTeam->team?->id)->toBe($team->id)
        ->and($editionTeam->edition?->entity_id)->toBe($context['edition'])
        ->and($squad->team_kind)->toBe(EntityKind::NationalTeam)
        ->and($squad->team?->id)->toBe($team->id)
        ->and($squad->person?->entity_id)->toBe($context['person'])
        ->and($squad->shirt_number)->toBe(10);
});
