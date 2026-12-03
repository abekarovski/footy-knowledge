<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The migrations' DDL commits the test transaction (MySQL DDL commits implicitly), so this test writes no rows and
// always leaves the schema fully migrated; RefreshDatabase then migrates fresh for the next test.

/**
 * Whether each table ("scopes") or column ("spells.team_id") exists, keyed by name in the given order.
 *
 * @param  list<string>  $names
 * @return array<string, bool>
 */
function scopeMigrationsExist(array $names): array
{
    $exist = [];
    foreach ($names as $name) {
        $parts = explode('.', $name);
        $exist[$name] = count($parts) === 1 ? Schema::hasTable($name) : Schema::hasColumn($parts[0], $parts[1]);
    }

    return $exist;
}

/**
 * The foreign keys of $table as "columns -> table(columns)", sorted.
 *
 * @return list<string>
 */
function scopeMigrationsForeignKeys(string $table): array
{
    return collect(Schema::getForeignKeys($table))
        ->map(fn (array $fk) => implode(',', $fk['columns']).' -> '.$fk['foreign_table'].'('.implode(',', $fk['foreign_columns']).')')
        ->sort()->values()->all();
}

it('rolls the twelve scope migrations back, restoring spells.club_id and honours.season, and migrates them again', function () {
    $files = glob(database_path('migrations/2026_11_30_1*.php')) ?: [];
    sort($files);
    expect($files)->toHaveCount(12);
    // Every later migration was written on top of the scope tables (matches, shootouts and team_names reference
    // editions and team_kinds, spells and the provenance columns the renamed spells.team_id; a later migration may touch
    // any of them). They roll back first and migrate again last, in the same order as the twelve, whatever their
    // date: the files whose names sort after the last of the twelve.
    $last = basename((string) end($files));
    $later = array_values(array_filter(
        glob(database_path('migrations/*.php')) ?: [],
        fn (string $file) => strcmp(basename($file), $last) > 0,
    ));
    sort($later);
    $files = [...$files, ...$later];

    /** @var array<string, object> $migrations */
    $migrations = [];
    foreach ($files as $file) {
        $migrations[basename($file)] = require $file;
    }
    // The migrations whose down() ran and whose up() has not run again yet, in down() order.
    $down = [];

    $added = [
        'national_teams', 'team_kinds', 'editions', 'edition_teams', 'squads', 'scopes', 'scope_entities',
        'puzzle_scopes', 'puzzles.context_id', 'round_sets.scope_id', 'spells.team_id', 'spells.team_kind',
        'honours.edition_id',
    ];
    $removed = ['honours.season', 'honours.competition_id', 'spells.club_id'];
    $names = [...$added, ...$removed];
    $expected = fn (bool $migrated) => [
        ...array_fill_keys($added, $migrated),
        ...array_fill_keys($removed, ! $migrated),
    ];

    try {
        foreach (array_reverse($migrations, true) as $name => $migration) {
            $migration->down();
            $down[] = $name;
        }

        expect(scopeMigrationsExist($names))->toBe($expected(false))
            ->and(scopeMigrationsForeignKeys('spells'))->toBe([
                'club_id -> clubs(entity_id)', 'person_id -> people(entity_id)',
            ])
            ->and(scopeMigrationsForeignKeys('honours'))->toBe([
                'competition_id -> competitions(entity_id)', 'winner_id -> entities(id)',
            ]);

        while ($down !== []) {
            $migrations[(string) end($down)]->up();
            array_pop($down);
        }

        expect(scopeMigrationsExist($names))->toBe($expected(true))
            ->and(scopeMigrationsForeignKeys('spells'))->toBe([
                'person_id -> people(entity_id)', 'team_id,team_kind -> entities(id,kind)', 'team_kind -> team_kinds(kind)',
            ])
            ->and(scopeMigrationsForeignKeys('honours'))->toBe([
                'edition_id -> editions(entity_id)', 'winner_id -> entities(id)',
            ])
            ->and(DB::table('team_kinds')->orderBy('kind')->pluck('kind')->all())->toBe(['club', 'national_team']);
    } finally {
        foreach (array_reverse($down) as $name) {
            $migrations[$name]->up();
        }
    }

    expect(scopeMigrationsExist($names))->toBe($expected(true));
});
