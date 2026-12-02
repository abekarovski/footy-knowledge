<?php

use App\Catalogue\EntityWriter;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\SpellRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The migrations' ALTER TABLE and DROP TABLE commit the test transaction (MySQL DDL commits implicitly), so these
// tests remove their rows themselves and always leave every migration applied. RefreshDatabase then migrates fresh
// for the next test (see SpellYearsMigrationTest).

/** The migrations of #24's schema, in the order they run. */
const CATALOGUE_FACT_MIGRATIONS = [
    '2026_12_03_100000_add_precision_apps_provenance_to_spells_table',
    '2026_12_03_100100_add_born_precision_to_people_table',
    '2026_12_03_100200_add_provenance_to_catalogue_facts',
    '2026_12_03_100300_create_matches_table',
    '2026_12_03_100400_create_goals_table',
    '2026_12_03_100500_create_shootouts_table',
    '2026_12_03_100600_create_team_names_table',
];

const CATALOGUE_PROVENANCE_COLUMNS = ['source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation'];

/** The columns each migration added to a table that existed before it. */
function catalogueAddedColumns(): array
{
    $date = fn (string $prefix) => ["{$prefix}_year", "{$prefix}_month", "{$prefix}_precision"];

    return [
        'spells' => ['started_month', 'started_precision', 'ended_month', 'ended_precision', 'league_apps', 'league_goals', ...CATALOGUE_PROVENANCE_COLUMNS],
        'people' => $date('born'),
        'club_stadiums' => CATALOGUE_PROVENANCE_COLUMNS,
        'honours' => CATALOGUE_PROVENANCE_COLUMNS,
        'editions' => [...$date('started'), ...$date('ended'), ...CATALOGUE_PROVENANCE_COLUMNS],
        'edition_teams' => CATALOGUE_PROVENANCE_COLUMNS,
        'squads' => CATALOGUE_PROVENANCE_COLUMNS,
    ];
}

/** @return list<object> */
function catalogueMigrations(): array
{
    return array_map(fn (string $name) => require database_path("migrations/$name.php"), CATALOGUE_FACT_MIGRATIONS);
}

it('creates matches, goals, shootouts and team_names and adds the columns, and migrate:rollback removes them again', function () {
    $migrations = catalogueMigrations();
    $added = catalogueAddedColumns();
    $before = array_combine(array_keys($added), array_map(fn (string $table) => Schema::getColumnListing($table), array_keys($added)));
    $tables = ['matches', 'goals', 'shootouts', 'team_names'];

    try {
        foreach ($tables as $table) {
            expect(Schema::hasTable($table))->toBeTrue();
        }
        expect(Schema::hasColumns('spells', $added['spells']))->toBeTrue();

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        foreach ($tables as $table) {
            expect(Schema::hasTable($table))->toBeFalse();
        }
        foreach ($added as $table => $columns) {
            expect(Schema::getColumnListing($table))->toBe(array_values(array_diff($before[$table], $columns)));
        }
    } finally {
        foreach ($migrations as $migration) {
            // Applied in order, and only what rollback removed.
            try {
                $migration->up();
            } catch (Throwable) {
                // Already applied (the test failed before its down()).
            }
        }
    }

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
    foreach ($added as $table => $columns) {
        expect(Schema::getColumnListing($table))->toBe($before[$table]);
    }
});

it('backfills the precision of the spells, people and editions stored before the migrations', function () {
    $migrations = catalogueMigrations();
    $writer = app(EntityWriter::class);
    $person = $writer->create(EntityKind::Person, 'Migration Player');
    $unborn = $writer->create(EntityKind::Person, 'Migration Player Without Birth Date');
    $club = $writer->create(EntityKind::Club, 'Migration Club');
    $league = $writer->create(EntityKind::Competition, 'Migration League', ['type' => CompetitionType::League]);
    $dated = $writer->create(EntityKind::Edition, '2020-21 Migration League', ['competition_id' => $league->id, 'season' => '2020-21']);
    $undated = $writer->create(EntityKind::Edition, '2021-22 Migration League', ['competition_id' => $league->id, 'season' => '2021-22']);
    $entityIds = [$person->id, $unborn->id, $club->id, $dated->id, $undated->id, $league->id];

    try {
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $now = now();
        DB::table('people')->where('entity_id', $person->id)->update(['born_on' => '1987-06-24']);
        $row = fn (?string $start, ?string $end, ?int $startYear, ?int $endYear) => [
            'person_id' => $person->id, 'team_id' => $club->id, 'team_kind' => 'club', 'role' => SpellRole::Player->value,
            'started_on' => $start, 'ended_on' => $end, 'started_year' => $startYear, 'ended_year' => $endYear,
            'is_loan' => false, 'created_at' => $now, 'updated_at' => $now,
        ];
        DB::table('spells')->insert([
            $row('2004-10-16', '2021-08-05', 2004, 2021),
            $row(null, null, 2010, 2012),
            $row('2013-01-02', null, 2013, null),
            $row(null, null, null, null),
        ]);
        DB::table('editions')->where('entity_id', $dated->id)->update(['started_on' => '2020-09-12', 'ended_on' => '2021-05-23']);
        DB::table('editions')->where('entity_id', $undated->id)->update(['started_on' => null, 'ended_on' => null]);

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $spells = DB::table('spells')->where('person_id', $person->id)->orderBy('id')->get();
        expect($spells->map(fn (object $s) => [$s->started_precision, $s->started_month, $s->ended_precision, $s->ended_month])->all())->toBe([
            ['day', 10, 'day', 8],
            ['year', null, 'year', null],
            ['day', 1, null, null],
            [null, null, null, null],
        ])
            ->and($spells->pluck('league_apps')->filter()->all())->toBe([])
            ->and($spells->pluck('source')->filter()->all())->toBe([]);

        $born = DB::table('people')->where('entity_id', $person->id)->first();
        $unknown = DB::table('people')->where('entity_id', $unborn->id)->first();
        expect([$born?->born_year, $born?->born_month, $born?->born_precision])->toBe([1987, 6, 'day'])
            ->and([$unknown?->born_year, $unknown?->born_month, $unknown?->born_precision])->toBe([null, null, null]);

        $with = DB::table('editions')->where('entity_id', $dated->id)->first();
        $without = DB::table('editions')->where('entity_id', $undated->id)->first();
        expect([$with?->started_year, $with?->started_month, $with?->started_precision, $with?->ended_year, $with?->ended_month, $with?->ended_precision])
            ->toBe([2020, 9, 'day', 2021, 5, 'day'])
            ->and([$without?->started_year, $without?->started_precision, $without?->ended_precision])->toBe([null, null, null]);
    } finally {
        foreach ($migrations as $migration) {
            try {
                $migration->up();
            } catch (Throwable) {
                // Already applied.
            }
        }
        DB::table('spells')->where('person_id', $person->id)->delete();
        DB::table('editions')->whereIn('entity_id', [$dated->id, $undated->id])->delete();
        DB::table('people')->whereIn('entity_id', [$person->id, $unborn->id])->delete();
        DB::table('clubs')->where('entity_id', $club->id)->delete();
        DB::table('competitions')->where('entity_id', $league->id)->delete();
        DB::table('entity_aliases')->whereIn('entity_id', $entityIds)->delete();
        DB::table('entities')->whereIn('id', $entityIds)->delete();
    }

    expect(DB::table('entities')->whereIn('id', $entityIds)->count())->toBe(0)
        ->and(Schema::hasColumns('spells', ['started_precision', 'league_apps', 'source']))->toBeTrue()
        ->and(Schema::hasTable('team_names'))->toBeTrue();
});
