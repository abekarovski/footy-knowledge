<?php

use App\Catalogue\EntityWriter;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleEntityRole;
use App\Enums\PuzzleSource;
use App\Enums\ScopeKind;
use App\Enums\TeamGender;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Puzzle;
use App\Models\Scope;
use App\Puzzles\PuzzleTags;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

// puzzles.tags (Wikidata QIDs) become puzzle_entities rows with role tag: Puzzle::syncEntities() on a save,
// PuzzleTags::sync() (first in ScopeResolver::resolve()) for entities that appear later and for rows written
// without the model. Scope membership then follows ScopeResolver's rule over every link.

/**
 * @param  array<string, mixed>  $attributes
 */
function ptgEntity(EntityKind $kind, string $qid, array $attributes = []): Entity
{
    return app(EntityWriter::class)->syncByQid($kind, $qid, "Tagged $qid", [], $attributes);
}

function ptgCompetition(string $qid): Entity
{
    return ptgEntity(EntityKind::Competition, $qid, ['type' => CompetitionType::League]);
}

function ptgEdition(Entity $competition, string $qid, string $season): Entity
{
    return ptgEntity(EntityKind::Edition, $qid, ['competition_id' => $competition->id, 'season' => $season]);
}

function ptgEditionTeam(Entity $edition, Entity $team): void
{
    EditionTeam::query()->create(['edition_id' => $edition->id, 'team_id' => $team->id, 'team_kind' => $team->kind]);
}

function ptgScope(string $slug, ScopeKind $kind, Entity $anchor, ?int $from = null, ?int $to = null): void
{
    Scope::query()->create([
        'slug' => $slug, 'name' => $slug, 'kind' => $kind, 'entity_id' => $anchor->id, 'from_year' => $from, 'to_year' => $to,
    ]);
}

/**
 * @param  list<string>|null  $tags
 */
function ptgQuickfire(?array $tags, ?Entity $context = null): Puzzle
{
    return Puzzle::query()->create([
        'game' => Game::Quickfire, 'source' => PuzzleSource::Authored, 'difficulty' => 2, 'tags' => $tags,
        'context_id' => $context?->id,
        'content' => ['question' => 'Who won it?', 'options' => ['A', 'B', 'C', 'D']], 'solution' => ['answer_index' => 0],
    ]);
}

/** @return list<array{int, string}> the puzzle's (entity_id, role) rows */
function ptgLinks(Puzzle $puzzle): array
{
    return DB::table('puzzle_entities')->where('puzzle_id', $puzzle->id)->orderBy('entity_id')->orderBy('role')->get()
        ->map(fn (object $row) => [(int) $row->entity_id, (string) $row->role])->all();
}

/** @return list<array{int, string}> the (entity_id, role) rows tags of these entities give */
function ptgTagRows(Entity ...$entities): array
{
    $rows = array_map(fn (Entity $e) => [$e->id, PuzzleEntityRole::Tag->value], $entities);
    sort($rows);

    return $rows;
}

/** @return list<string> */
function ptgScopesOf(Puzzle $puzzle): array
{
    return DB::table('puzzle_scopes')->join('scopes', 'scopes.id', '=', 'puzzle_scopes.scope_id')
        ->where('puzzle_scopes.puzzle_id', $puzzle->id)->orderBy('scopes.slug')->pluck('scopes.slug')->all();
}

it('gives a puzzle one tag row per known tag, next to its other links', function () {
    $competition = ptgCompetition('Q990101');
    $club = ptgEntity(EntityKind::Club, 'Q990102');
    $nation = ptgEntity(EntityKind::Nation, 'Q990103');
    $stadium = ptgEntity(EntityKind::Stadium, 'Q990104');
    $person = ptgEntity(EntityKind::Person, 'Q990105');

    $puzzle = ptgQuickfire(['Q990101', 'Q990102', 'Q990103', 'Q990104', 'Q990105'], context: $competition);

    expect(ptgLinks($puzzle))->toBe([
        [$competition->id, PuzzleEntityRole::Context->value],
        ...ptgTagRows($competition, $club, $nation, $stadium, $person),
    ])->and($puzzle->fresh()?->tags)->toBe(['Q990101', 'Q990102', 'Q990103', 'Q990104', 'Q990105']);
});

it('gives a puzzle without tags no tag row', function () {
    ptgCompetition('Q990101');

    expect(ptgLinks(ptgQuickfire(null)))->toBe([])
        ->and(ptgLinks(ptgQuickfire([])))->toBe([]);
});

it('puts a question into the competition, era and club scopes of its tags', function () {
    $competition = ptgCompetition('Q990101');
    $edition = ptgEdition($competition, 'Q990111', '2022-23');
    $club = ptgEntity(EntityKind::Club, 'Q990102');
    ptgEditionTeam($edition, $club);
    ptgScope('competition', ScopeKind::Competition, $competition);
    ptgScope('era-in', ScopeKind::Era, $competition, 2020);
    ptgScope('era-out', ScopeKind::Era, $competition, 2000, 2019);
    ptgScope('club', ScopeKind::Club, $club);
    $puzzle = ptgQuickfire(['Q990101', 'Q990111', 'Q990102']);

    $this->artisan('scopes:resolve')->assertSuccessful();

    expect(ptgScopesOf($puzzle))->toBe(['club', 'competition', 'era-in']);
});

it('puts a question into the nation scope of its national team and nation tags', function () {
    $nation = ptgEntity(EntityKind::Nation, 'Q990103');
    ptgEntity(EntityKind::NationalTeam, 'Q990106', ['nation_id' => $nation->id, 'gender' => TeamGender::Men]);
    $other = ptgEntity(EntityKind::Nation, 'Q990107');
    ptgScope('nation', ScopeKind::Nation, $nation);
    ptgScope('other-nation', ScopeKind::Nation, $other);
    $puzzle = ptgQuickfire(['Q990106', 'Q990103']);

    $this->artisan('scopes:resolve')->assertSuccessful();

    expect(ptgScopesOf($puzzle))->toBe(['nation']);
});

it('skips a tag with no entity and adds its row on the next scopes:resolve once the entity exists', function () {
    $club = ptgEntity(EntityKind::Club, 'Q990102');
    $puzzle = ptgQuickfire(['Q990102', 'Q990101']);
    expect(ptgLinks($puzzle))->toBe(ptgTagRows($club));

    $competition = ptgCompetition('Q990101');
    ptgScope('competition', ScopeKind::Competition, $competition);
    ptgEditionTeam(ptgEdition($competition, 'Q990111', '2022-23'), $club);
    $this->artisan('scopes:resolve')->assertSuccessful();

    expect(ptgLinks($puzzle))->toBe(ptgTagRows($club, $competition))
        ->and(ptgScopesOf($puzzle))->toBe(['competition']);
});

it('removes the rows of tags taken off through the model', function () {
    $competition = ptgCompetition('Q990101');
    $club = ptgEntity(EntityKind::Club, 'Q990102');
    ptgScope('club', ScopeKind::Club, $club);
    $this->artisan('scopes:resolve')->assertSuccessful();
    $puzzle = ptgQuickfire(['Q990101', 'Q990102']);

    $puzzle->update(['tags' => ['Q990102']]);
    expect(ptgLinks($puzzle))->toBe(ptgTagRows($club))
        ->and(ptgScopesOf($puzzle))->toBe(['club']);

    $puzzle->update(['tags' => null]);
    expect(ptgLinks($puzzle))->toBe([])
        ->and(ptgScopesOf($puzzle))->toBe([])
        ->and($competition->exists)->toBeTrue();
});

it('brings rows written without the model in line on the next resolve', function () {
    $competition = ptgCompetition('Q990101');
    $club = ptgEntity(EntityKind::Club, 'Q990102');
    $changed = ptgQuickfire(['Q990101', 'Q990102'], context: $competition);
    $cleared = ptgQuickfire(['Q990102']);
    $added = ptgQuickfire(null);

    DB::table('puzzles')->where('id', $changed->id)->update(['tags' => json_encode(['Q990102'])]);
    DB::table('puzzles')->where('id', $cleared->id)->update(['tags' => null]);
    DB::table('puzzles')->where('id', $added->id)->update(['tags' => json_encode(['Q990101'])]);

    expect(app(PuzzleTags::class)->sync())->toBe(3)
        ->and(ptgLinks($changed))->toBe([[$competition->id, PuzzleEntityRole::Context->value], ...ptgTagRows($club)])
        ->and(ptgLinks($cleared))->toBe([])
        ->and(ptgLinks($added))->toBe(ptgTagRows($competition));
});

it('derives the rows of more puzzles than one chunk', function () {
    $club = ptgEntity(EntityKind::Club, 'Q990102');
    $row = [
        'game' => Game::Quickfire->value, 'source' => PuzzleSource::Authored->value, 'tags' => json_encode(['Q990102']),
        'content' => '{}', 'solution' => '{}',
    ];
    DB::table('puzzles')->insert(array_fill(0, 1001, $row));

    expect(app(PuzzleTags::class)->sync())->toBe(1001)
        ->and(DB::table('puzzle_entities')->where('role', 'tag')->where('entity_id', $club->id)->count())->toBe(1001)
        ->and(app(PuzzleTags::class)->sync())->toBe(0);
});

it('writes nothing to puzzle_entities on a second resolve', function () {
    $competition = ptgCompetition('Q990101');
    ptgScope('competition', ScopeKind::Competition, $competition);
    $puzzle = ptgQuickfire(['Q990101', 'Q999999']);
    $this->artisan('scopes:resolve')->assertSuccessful();
    $before = DB::table('puzzle_entities')->orderBy('id')->get()->all();

    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1 && str_contains($query->sql, 'puzzle_entities')) {
            $writes[] = $query->sql;
        }
    });
    $this->artisan('scopes:resolve')->assertSuccessful();

    expect($writes)->toBe([])
        ->and(DB::table('puzzle_entities')->orderBy('id')->get()->all())->toEqual($before)
        ->and(ptgScopesOf($puzzle))->toBe(['competition']);
});

it('puts an Associations puzzle into the scopes of its club and person tags, never by its nation or stadium tags', function () {
    $club = ptgEntity(EntityKind::Club, 'Q990102');
    $nation = ptgEntity(EntityKind::Nation, 'Q990103');
    $stadium = ptgEntity(EntityKind::Stadium, 'Q990104');
    ptgScope('club', ScopeKind::Club, $club);
    ptgScope('nation', ScopeKind::Nation, $nation);
    $answer = fn (string $text) => ['text' => $text, 'entity_id' => null];
    $associations = fn (array $tags) => Puzzle::query()->create([
        'game' => Game::Associations, 'source' => PuzzleSource::Generated, 'difficulty' => 3, 'tags' => $tags,
        'content' => ['columns' => array_map(fn (string $k) => ['key' => $k, 'clues' => ["{$k}1", "{$k}2", "{$k}3", "{$k}4"]], ['A', 'B', 'C', 'D'])],
        'solution' => [
            'columns' => array_map(fn (string $k) => ['key' => $k, 'answer' => $answer("Answer $k"), 'extra_aliases' => []], ['A', 'B', 'C', 'D']),
            'final' => ['text' => 'Tagged', 'accept' => [], 'keyword_groups' => []],
        ],
    ]);
    $withClub = $associations(['Q990102', 'Q990103', 'Q990104']);
    $withoutClub = $associations(['Q990103', 'Q990104']);

    $this->artisan('scopes:resolve')->assertSuccessful();

    expect(ptgLinks($withClub))->toBe(ptgTagRows($club, $nation, $stadium))
        ->and(ptgLinks($withoutClub))->toBe(ptgTagRows($nation, $stadium))
        ->and(ptgScopesOf($withClub))->toBe(['club'])
        ->and(ptgScopesOf($withoutClub))->toBe([]);
});
