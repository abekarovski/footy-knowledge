<?php

use App\Catalogue\EntityWriter;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Models\Edition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The migration's ALTER TABLE commits the test transaction (MySQL DDL commits implicitly), so these tests remove
// their rows themselves and always leave honours with edition_id; RefreshDatabase then migrates fresh for the next test.

function honoursMigration(): object
{
    return require database_path('migrations/2026_11_30_100600_move_honours_season_to_editions.php');
}

/**
 * The honours as sorted [competition_id, season, winner_id] triples, read from honours.season (before the migration
 * or after its down()) or through the edition (after its up()).
 *
 * @return list<array{int, string, int}>
 */
function honourTriples(): array
{
    $rows = Schema::hasColumn('honours', 'season')
        ? DB::table('honours')->get(['competition_id', 'season', 'winner_id'])
        : DB::table('honours')->join('editions', 'editions.entity_id', '=', 'honours.edition_id')
            ->get(['editions.competition_id', 'editions.season', 'honours.winner_id']);

    return $rows->map(fn (object $r) => [(int) $r->competition_id, (string) $r->season, (int) $r->winner_id])
        ->sortBy(fn (array $t) => json_encode($t))->values()->all();
}

/**
 * Deletes the rows a test made after the DDL committed its transaction, and the edition entities the migration made.
 *
 * @param  list<int>  $entityIds
 */
function cleanUpHonoursMigration(object $migration, array $entityIds): void
{
    if (! Schema::hasColumn('honours', 'edition_id')) {
        $migration->up();
    }
    $editionIds = DB::table('editions')->pluck('entity_id')->all();
    $ids = [...$entityIds, ...$editionIds];
    DB::table('honours')->delete();
    DB::table('editions')->delete();
    foreach (['competitions', 'clubs', 'nations'] as $table) {
        DB::table($table)->whereIn('entity_id', $ids)->delete();
    }
    DB::table('entity_aliases')->whereIn('entity_id', $ids)->delete();
    DB::table('entities')->whereIn('id', $ids)->delete();
}

it('runs on an empty honours table', function () {
    $migration = honoursMigration();

    try {
        $migration->down();
        expect(Schema::hasColumns('honours', ['competition_id', 'season']))->toBeTrue()
            ->and(Schema::hasColumn('honours', 'edition_id'))->toBeFalse();

        $migration->up();

        expect(Schema::hasColumn('honours', 'edition_id'))->toBeTrue()
            ->and(Schema::hasColumn('honours', 'season'))->toBeFalse()
            ->and(Schema::hasColumn('honours', 'competition_id'))->toBeFalse()
            ->and(DB::table('editions')->count())->toBe(0);
    } finally {
        cleanUpHonoursMigration($migration, []);
    }
});

it('refuses an unreadable season before it changes the schema, so a fixed table migrates on the next run', function () {
    $migration = honoursMigration();
    $writer = app(EntityWriter::class);
    $league = $writer->create(EntityKind::Competition, 'Premier League', ['type' => CompetitionType::League]);
    $cup = $writer->create(EntityKind::Competition, 'FIFA World Cup', ['type' => CompetitionType::International]);
    $city = $writer->create(EntityKind::Club, 'Manchester City');
    $entityIds = [$league->id, $cup->id, $city->id];

    try {
        $migration->down();

        $now = now();
        $row = fn (int $competition, string $season) => [
            'competition_id' => $competition, 'season' => $season, 'winner_id' => $city->id, 'created_at' => $now, 'updated_at' => $now,
        ];
        DB::table('honours')->insert([
            $row($league->id, '1999-2000'),
            $row($cup->id, '2022/23'),
            $row($league->id, '2022-23'),
        ]);
        $before = honourTriples();

        expect(fn () => $migration->up())->toThrow(
            RuntimeException::class,
            "honours has seasons that are neither YYYY nor YYYY-YY: competition $league->id season \"1999-2000\", competition $cup->id season \"2022/23\"",
        );

        // Nothing changed: the schema, the rows, no edition.
        expect(Schema::hasColumns('honours', ['competition_id', 'season']))->toBeTrue()
            ->and(Schema::hasColumn('honours', 'edition_id'))->toBeFalse()
            ->and(honourTriples())->toBe($before)
            ->and(DB::table('editions')->count())->toBe(0);

        // Once the seasons are fixed, the same migration runs.
        DB::table('honours')->where('season', '1999-2000')->update(['season' => '1999-00']);
        DB::table('honours')->where('season', '2022/23')->update(['season' => '2022']);
        $migration->up();

        expect(DB::table('honours')->whereNull('edition_id')->count())->toBe(0)
            ->and(Edition::query()->orderBy('season')->pluck('season')->all())->toBe(['1999-00', '2022', '2022-23']);
    } finally {
        if (! Schema::hasColumn('honours', 'edition_id')) {
            DB::table('honours')->delete();
        }
        cleanUpHonoursMigration($migration, $entityIds);
    }
});

it('moves every honours season into one edition per competition and season, and back', function () {
    $migration = honoursMigration();
    $writer = app(EntityWriter::class);
    $league = $writer->create(EntityKind::Competition, 'Premier League', ['type' => CompetitionType::League]);
    $cup = $writer->create(EntityKind::Competition, 'FIFA World Cup', ['type' => CompetitionType::International]);
    $city = $writer->create(EntityKind::Club, 'Manchester City');
    $arsenal = $writer->create(EntityKind::Club, 'Arsenal');
    $argentina = $writer->create(EntityKind::Nation, 'Argentina');
    $entityIds = [$league->id, $cup->id, $city->id, $arsenal->id, $argentina->id];

    try {
        $migration->down();

        $now = now();
        $row = fn (int $competition, string $season, int $winner) => [
            'competition_id' => $competition, 'season' => $season, 'winner_id' => $winner, 'created_at' => $now, 'updated_at' => $now,
        ];
        DB::table('honours')->insert([
            $row($league->id, '2022-23', $city->id),
            $row($league->id, '2022-23', $arsenal->id),
            $row($league->id, '2021-22', $city->id),
            $row($cup->id, '2022', $argentina->id),
        ]);
        $before = honourTriples();

        $migration->up();

        $editions = Edition::query()->orderBy('season')->get();
        expect($editions->map(fn (Edition $e) => [$e->competition_id, $e->season, $e->first_year, $e->last_year, $e->entity?->name])->all())
            ->toBe([
                [$league->id, '2021-22', 2021, 2022, '2021-22 Premier League'],
                [$cup->id, '2022', 2022, 2022, '2022 FIFA World Cup'],
                [$league->id, '2022-23', 2022, 2023, '2022-23 Premier League'],
            ])
            ->and($editions->every(fn (Edition $e) => $e->entity?->kind === EntityKind::Edition))->toBeTrue()
            ->and(DB::table('honours')->whereNull('edition_id')->count())->toBe(0)
            ->and(DB::table('honours')->count())->toBe(4)
            ->and(honourTriples())->toBe($before);

        $migration->down();

        expect(Schema::hasColumn('honours', 'edition_id'))->toBeFalse()
            ->and(honourTriples())->toBe($before);

        // A second up() reuses the editions it made the first time.
        $migration->up();

        expect(Edition::query()->count())->toBe(3)
            ->and(honourTriples())->toBe($before);
    } finally {
        cleanUpHonoursMigration($migration, $entityIds);
    }

    expect(DB::table('entities')->whereIn('id', $entityIds)->count())->toBe(0)
        ->and(DB::table('editions')->count())->toBe(0)
        ->and(Schema::hasColumn('honours', 'edition_id'))->toBeTrue();
});
