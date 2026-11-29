<?php

use App\Catalogue\EntityWriter;
use App\Enums\EntityKind;
use App\Enums\SpellRole;
use App\Models\Entity;
use App\Models\Spell;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The migration's ALTER TABLE commits the test transaction (MySQL DDL commits implicitly), so this test removes
// its rows itself and always leaves the columns in place. RefreshDatabase then migrates fresh for the next test:
// at teardown it sets RefreshDatabaseState::$migrated to false when the PDO is no longer in a transaction
// (beginDatabaseTransaction()), and refreshTestDatabase() runs migrate:fresh while $migrated is false.

it('backfills started_year and ended_year of the spells stored before the migration', function () {
    $migration = require database_path('migrations/2026_11_29_100000_add_years_to_spells_table.php');
    $writer = app(EntityWriter::class);
    $person = $writer->create(EntityKind::Person, 'Migration Player');
    $club = $writer->create(EntityKind::Club, 'Migration Club');
    $entityIds = [$person->id, $club->id];

    try {
        $migration->down();
        expect(Schema::hasColumns('spells', ['started_year', 'ended_year']))->toBeFalse();

        $now = now();
        $row = fn (string $role, ?string $start, ?string $end) => [
            'person_id' => $person->id, 'team_id' => $club->id, 'team_kind' => 'club', 'role' => $role, 'started_on' => $start, 'ended_on' => $end,
            'is_loan' => false, 'created_at' => $now, 'updated_at' => $now,
        ];
        DB::table('spells')->insert([
            $row(SpellRole::Player->value, '2004-10-16', '2021-08-05'),
            $row(SpellRole::Player->value, '2021-08-10', null),
            $row(SpellRole::Player->value, null, '1999-06-30'),
            $row(SpellRole::Player->value, null, null),
            $row(SpellRole::Coach->value, '2030-07-01', null),
        ]);

        $migration->up();

        expect(Spell::query()->where('person_id', $person->id)->orderBy('id')->get()
            ->map(fn (Spell $s) => [$s->role, $s->started_on?->format('Y-m-d'), $s->ended_on?->format('Y-m-d'), $s->started_year, $s->ended_year])->all())
            ->toBe([
                [SpellRole::Player, '2004-10-16', '2021-08-05', 2004, 2021],
                [SpellRole::Player, '2021-08-10', null, 2021, null],
                [SpellRole::Player, null, '1999-06-30', null, 1999],
                [SpellRole::Player, null, null, null, null],
                [SpellRole::Coach, '2030-07-01', null, 2030, null],
            ]);
    } finally {
        if (! Schema::hasColumns('spells', ['started_year', 'ended_year'])) {
            $migration->up();
        }
        DB::table('spells')->where('person_id', $person->id)->delete();
        DB::table('people')->whereIn('entity_id', $entityIds)->delete();
        DB::table('clubs')->whereIn('entity_id', $entityIds)->delete();
        DB::table('entity_aliases')->whereIn('entity_id', $entityIds)->delete();
        DB::table('entities')->whereIn('id', $entityIds)->delete();
    }

    expect(Entity::query()->whereIn('id', $entityIds)->count())->toBe(0)
        ->and(Schema::hasColumns('spells', ['started_year', 'ended_year']))->toBeTrue();
});
