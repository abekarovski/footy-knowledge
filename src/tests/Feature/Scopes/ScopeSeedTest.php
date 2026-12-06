<?php

use App\Models\Scope;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogueFixture;

// db:seed with the live content pack (scopes.json) and the fixture catalogue snapshot: the scopes it seeds, and a
// second seed and content:sync that change no row.

afterEach(function () {
    CatalogueFixture::cleanup();
});

/**
 * The tables a second db:seed and content:sync must leave untouched, each with the columns of its key.
 *
 * @return array<string, list<string>>
 */
function scopeSeedTables(): array
{
    return [
        'puzzles' => ['id'], 'puzzle_entities' => ['id'], 'scopes' => ['id'],
        'scope_entities' => ['scope_id', 'entity_id'], 'puzzle_scopes' => ['puzzle_id', 'scope_id'], 'spells' => ['id'],
    ];
}

/**
 * Every row of scopeSeedTables(), every column included, in key order.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function scopeSeedRows(): array
{
    $rows = [];
    foreach (scopeSeedTables() as $table => $key) {
        $query = DB::table($table);
        foreach ($key as $column) {
            $query->orderBy($column);
        }
        $rows[$table] = $query->get()->map(fn (object $row) => (array) $row)->all();
    }

    return $rows;
}

it('db:seed seeds the four scopes and puts the World Cup questions and the tagged Zidane puzzle into world-cup', function () {
    config(['content.catalogue_path' => CatalogueFixture::make()]);

    $this->seed();

    $puzzles = fn (string $slug) => DB::table('puzzle_scopes')
        ->join('scopes', 'scopes.id', '=', 'puzzle_scopes.scope_id')
        ->join('puzzles', 'puzzles.id', '=', 'puzzle_scopes.puzzle_id')
        ->where('scopes.slug', $slug)
        ->orderBy('puzzles.label')
        ->pluck('puzzles.label')->all();

    $scopesOf = fn (string $label) => DB::table('puzzle_scopes')
        ->join('scopes', 'scopes.id', '=', 'puzzle_scopes.scope_id')
        ->join('puzzles', 'puzzles.id', '=', 'puzzle_scopes.puzzle_id')
        ->where('puzzles.label', $label)
        ->orderBy('scopes.slug')
        ->pluck('scopes.slug')->all();

    $worldCup = [
        'world-cup-1930-winner', 'world-cup-2014-host', 'world-cup-2022-winner', 'zinedine-zidane',
        // Associations (#122): tagged with the World Cup (Q19317); their column answers are nations, which decide no scope.
        'nations-that-stunned-a-giant-at-a-world-cup', 'tiny-nations-at-a-world-cup',
    ];

    // The World Cup puzzles $worldCup does not name that are not a trivia or generated Quickfire question (any other
    // game is unexpected).
    $unexpected = fn () => DB::table('puzzle_scopes')
        ->join('scopes', 'scopes.id', '=', 'puzzle_scopes.scope_id')
        ->join('puzzles', 'puzzles.id', '=', 'puzzle_scopes.puzzle_id')
        ->where('scopes.slug', 'world-cup')
        ->whereNotIn('puzzles.label', $worldCup)
        ->orderBy('puzzles.label')
        ->get(['puzzles.label', 'puzzles.game'])
        ->reject(fn (object $puzzle) => $puzzle->game === 'quickfire' && preg_match('/^(trivia|gen)-/', $puzzle->label) === 1)
        ->pluck('label')->all();

    expect(Scope::query()->orderBy('slug')->pluck('slug')->all())
        ->toBe(['pl-since-1992', 'premier-league', 'spain-nt', 'world-cup'])
        ->and($puzzles('world-cup'))->toContain(...$worldCup)
        // Every other World Cup puzzle is a trivia or a generated Quickfire question.
        ->and($unexpected())->toBe([])
        ->and(DB::table('puzzles')->whereIn('label', $puzzles('world-cup'))->orderBy('game')->pluck('game')->unique()->values()->all())
        ->toBe(['associations', 'quickfire', 'step_by_step'])
        ->and($scopesOf('zinedine-zidane'))->toBe(['world-cup'])
        ->and($scopesOf('ajax'))->toBe([]);
});

it('a second db:seed and content:sync change no row of the puzzles, their links, the scopes and the spells', function () {
    config(['content.catalogue_path' => CatalogueFixture::make()]);
    $this->seed();
    $before = scopeSeedRows();
    expect(array_map('count', $before))->each->toBeGreaterThan(0);

    // A rewritten row would get a later updated_at; a statement that writes would show up here even when it
    // writes the same values back.
    $this->travel(5)->minutes();
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace)\b.*?`('.implode('|', array_keys(scopeSeedTables())).')`/is', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $this->artisan('db:seed', ['--force' => true])
        ->expectsOutputToContain('scope_entities: ')
        ->expectsOutputToContain('puzzle_scopes: ')
        ->assertSuccessful();
    $this->artisan('content:sync')
        ->expectsOutputToContain('scopes: 4 unchanged')
        ->assertSuccessful();

    expect($writes)->toBe([])
        ->and(scopeSeedRows())->toBe($before);
});
