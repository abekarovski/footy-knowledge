<?php

use App\Catalogue\EntityWriter;
use App\Enums\EntityKind;
use App\Enums\SpellRole;
use App\Enums\TeamGender;
use App\Models\Spell;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The migration's ALTER TABLE commits the test transaction (MySQL DDL commits implicitly), so this test removes
// its rows itself and always leaves spells with team_id and team_kind; RefreshDatabase then migrates fresh for the
// next test.

it('renames spells.club_id to team_id with team_kind club, and back', function () {
    $migration = require database_path('migrations/2026_11_30_100200_rename_spells_club_id_to_team_id.php');
    $writer = app(EntityWriter::class);
    $person = $writer->create(EntityKind::Person, 'Migration Player');
    $club = $writer->create(EntityKind::Club, 'Migration Club');
    $other = $writer->create(EntityKind::Club, 'Other Migration Club');
    $team = $writer->create(EntityKind::NationalTeam, 'Migration National Team', ['gender' => TeamGender::Men]);
    $entityIds = [$person->id, $club->id, $other->id, $team->id];

    try {
        $migration->down();
        expect(Schema::hasColumn('spells', 'club_id'))->toBeTrue()
            ->and(Schema::hasColumn('spells', 'team_id'))->toBeFalse()
            ->and(Schema::hasColumn('spells', 'team_kind'))->toBeFalse();

        $now = now();
        $row = fn (int $clubId, string $role, ?int $start) => [
            'person_id' => $person->id, 'club_id' => $clubId, 'role' => $role, 'started_year' => $start,
            'is_loan' => false, 'created_at' => $now, 'updated_at' => $now,
        ];
        DB::table('spells')->insert([
            $row($club->id, SpellRole::Player->value, 2004),
            $row($other->id, SpellRole::Player->value, 2021),
            $row($club->id, SpellRole::Coach->value, 2030),
        ]);
        $ids = DB::table('spells')->where('person_id', $person->id)->orderBy('id')->pluck('id')->all();

        $migration->up();

        expect(Schema::hasColumn('spells', 'club_id'))->toBeFalse()
            ->and(Spell::query()->where('person_id', $person->id)->orderBy('id')->get()
                ->map(fn (Spell $s) => [$s->id, $s->team_id, $s->team_kind, $s->role, $s->started_year])->all())
            ->toBe([
                [$ids[0], $club->id, EntityKind::Club, SpellRole::Player, 2004],
                [$ids[1], $other->id, EntityKind::Club, SpellRole::Player, 2021],
                [$ids[2], $club->id, EntityKind::Club, SpellRole::Coach, 2030],
            ]);

        Spell::query()->create(['person_id' => $person->id, 'team_id' => $team->id, 'team_kind' => EntityKind::NationalTeam, 'role' => SpellRole::Player, 'started_year' => 2006]);

        // A national team spell can't point at clubs: down() deletes it and keeps every club spell.
        $migration->down();

        expect(Schema::hasColumn('spells', 'team_kind'))->toBeFalse()
            ->and(DB::table('spells')->where('person_id', $person->id)->orderBy('id')->get(['id', 'club_id'])
                ->map(fn (object $s) => [(int) $s->id, (int) $s->club_id])->all())
            ->toBe([[$ids[0], $club->id], [$ids[1], $other->id], [$ids[2], $club->id]])
            ->and(fn () => DB::table('spells')->insert($row($person->id, SpellRole::Player->value, 2010)))
            ->toThrow(QueryException::class, 'foreign key constraint fails');

        $migration->up();
    } finally {
        if (! Schema::hasColumn('spells', 'team_kind')) {
            $migration->up();
        }
        DB::table('spells')->where('person_id', $person->id)->delete();
        DB::table('people')->whereIn('entity_id', $entityIds)->delete();
        DB::table('clubs')->whereIn('entity_id', $entityIds)->delete();
        DB::table('national_teams')->whereIn('entity_id', $entityIds)->delete();
        DB::table('entity_aliases')->whereIn('entity_id', $entityIds)->delete();
        DB::table('entities')->whereIn('id', $entityIds)->delete();
    }

    expect(DB::table('entities')->whereIn('id', $entityIds)->count())->toBe(0)
        ->and(Schema::hasColumns('spells', ['team_id', 'team_kind']))->toBeTrue()
        ->and(Schema::hasColumn('spells', 'club_id'))->toBeFalse();
});
