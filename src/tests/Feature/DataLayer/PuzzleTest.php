<?php

use App\Catalogue\EntityWriter;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleEntityRole;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\RoundSetKind;
use App\Enums\TeamGender;
use App\Models\Entity;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\RoundPuzzle;
use App\Models\RoundSet;
use App\Puzzles\PuzzleLockedException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * A valid content + solution for each game.
 *
 * @return array{content: array<string, mixed>, solution: array<string, mixed>}
 */
function validPuzzleData(Game $game): array
{
    $answer = fn (string $text) => ['text' => $text, 'entity_id' => null];

    return match ($game) {
        Game::Connections => [
            'content' => ['title' => 'Match the player to his country'],
            'solution' => ['pairs' => array_map(fn (int $i) => ['left' => $answer("Player $i"), 'right' => $answer("Nation $i")], range(1, 10))],
        ],
        Game::Quickfire => [
            'content' => ['question' => 'Who won Euro 2016?', 'options' => ['France', 'Germany', 'Spain', 'Portugal']],
            'solution' => ['answer_index' => 3],
        ],
        Game::StepByStep => [
            'content' => ['steps' => array_map(fn (int $i) => "Clue $i", range(1, 7))],
            'solution' => ['answer' => $answer('Ajax'), 'extra_aliases' => ['afc ajax']],
        ],
        Game::Associations => [
            'content' => ['columns' => array_map(fn (string $k) => ['key' => $k, 'clues' => ["{$k}1", "{$k}2", "{$k}3", "{$k}4"]], ['A', 'B', 'C', 'D'])],
            'solution' => [
                'columns' => array_map(fn (string $k) => ['key' => $k, 'answer' => $answer("Answer $k"), 'extra_aliases' => []], ['A', 'B', 'C', 'D']),
                'final' => ['text' => 'Players who have never won the UEFA Champions League', 'accept' => [], 'keyword_groups' => [['champions league', ' cl '], [' never ', ' not ']]],
            ],
        ],
        Game::LongestWord => [
            'content' => ['letters' => mb_str_split('ACADEMYOAEDR')],
            'solution' => ['best_word' => 'ACADEMY'],
        ],
    };
}

/**
 * @param  array{content: array<string, mixed>, solution: array<string, mixed>}  $data
 */
function makePuzzle(Game $game, ?array $data = null): Puzzle
{
    return Puzzle::query()->create(['game' => $game, 'source' => PuzzleSource::Authored, ...($data ?? validPuzzleData($game))]);
}

it('accepts a valid puzzle of every game', function (Game $game) {
    $puzzle = makePuzzle($game);

    expect($puzzle->status)->toBe(PuzzleStatus::Draft)
        ->and(Puzzle::sameJson($puzzle->fresh()?->solution, validPuzzleData($game)['solution']))->toBeTrue();
})->with(Game::cases());

it('rejects a puzzle of the wrong shape', function (Game $game, Closure $break) {
    $data = validPuzzleData($game);
    $break($data);

    expect(fn () => makePuzzle($game, $data))->toThrow(ValidationException::class);
})->with([
    'associations with 3 clues' => [Game::Associations, function (array &$d) {
        $d['content']['columns'][0]['clues'] = ['a', 'b', 'c'];
    }],
    'step by step with 6 steps' => [Game::StepByStep, function (array &$d) {
        array_pop($d['content']['steps']);
    }],
    'connections with 9 pairs' => [Game::Connections, function (array &$d) {
        array_pop($d['solution']['pairs']);
    }],
    'quickfire with 3 options' => [Game::Quickfire, function (array &$d) {
        array_pop($d['content']['options']);
    }],
    'quickfire answer_index 4' => [Game::Quickfire, function (array &$d) {
        $d['solution']['answer_index'] = 4;
    }],
    'quickfire duplicate options' => [Game::Quickfire, function (array &$d) {
        $d['content']['options'][1] = 'France';
    }],
    'connections right texts equal after norm' => [Game::Connections, function (array &$d) {
        $d['solution']['pairs'][4]['right']['text'] = 'NATION-1!';
    }],
    'associations content keys out of order' => [Game::Associations, function (array &$d) {
        [$d['content']['columns'][0]['key'], $d['content']['columns'][1]['key']] = ['B', 'A'];
    }],
    'associations solution keys out of order' => [Game::Associations, function (array &$d) {
        $d['solution']['columns'][3]['key'] = 'E';
    }],
    'unknown entity_id' => [Game::StepByStep, function (array &$d) {
        $d['solution']['answer']['entity_id'] = 999_999;
    }],
    'answer without entity_id key' => [Game::Connections, function (array &$d) {
        unset($d['solution']['pairs'][0]['left']['entity_id']);
    }],
    'unexpected solution key' => [Game::Quickfire, function (array &$d) {
        $d['solution']['answer'] = 'Portugal';
    }],
    'longest word lowercase letter' => [Game::LongestWord, function (array &$d) {
        $d['content']['letters'][0] = 'a';
    }],
    'difficulty 6' => [Game::Quickfire, function (array &$d) {
        $d['difficulty'] = 6;
    }],
]);

it('keeps the spaces of Associations keywords', function () {
    $puzzle = makePuzzle(Game::Associations)->fresh();

    expect(Arr::get($puzzle?->solution ?? [], 'final.keyword_groups'))->toBe([['champions league', ' cl '], [' never ', ' not ']]);
});

it('derives puzzle_entities from the solution', function () {
    $writer = app(EntityWriter::class);
    $modric = $writer->create(EntityKind::Person, 'Luka Modrić');
    $croatia = $writer->create(EntityKind::Nation, 'Croatia');
    $data = validPuzzleData(Game::Connections);
    $data['solution']['pairs'][0] = ['left' => ['text' => 'Luka Modrić', 'entity_id' => $modric->id], 'right' => ['text' => 'Croatia', 'entity_id' => $croatia->id]];

    $puzzle = makePuzzle(Game::Connections, $data);
    $links = fn () => $puzzle->entityLinks()->orderBy('entity_id')->get()->map(fn ($l) => [$l->entity_id, $l->role])->all();
    expect($links())->toBe([[$modric->id, PuzzleEntityRole::Left], [$croatia->id, PuzzleEntityRole::Right]]);

    $data['solution']['pairs'][0]['right']['entity_id'] = null;
    $puzzle->update(['solution' => $data['solution']]);
    expect($links())->toBe([[$modric->id, PuzzleEntityRole::Left]]);
});

it('never serialises a puzzle solution, its context, difficulty, tags or a round secret', function () {
    $euros = app(EntityWriter::class)->create(EntityKind::Competition, 'UEFA European Championship', ['type' => CompetitionType::International]);
    $puzzle = makePuzzle(Game::Quickfire, [...validPuzzleData(Game::Quickfire), 'context_id' => $euros->id, 'difficulty' => 3, 'tags' => [$euros->id]]);
    $puzzle->load('context');
    $round = Round::query()->create([
        'round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id,
        'game' => Game::LongestWord, 'position' => 1,
        'payload' => ['letters' => mb_str_split('ACADEMYOAEDR')], 'secret' => ['seed_word' => 'ACADEMY', 'best_word' => 'ACADEMY'],
    ]);

    expect($puzzle->relationLoaded('context'))->toBeTrue()
        ->and($puzzle->difficulty)->toBe(3)
        ->and($puzzle->tags)->toBe([$euros->id])
        ->and($puzzle->toArray())->not->toHaveKey('solution')->not->toHaveKey('context_id')->not->toHaveKey('context')
        ->not->toHaveKey('difficulty')->not->toHaveKey('tags')->toHaveKey('content')
        ->and($puzzle->toJson())->not->toContain('answer_index')
        ->and($puzzle->toJson())->not->toContain('UEFA European Championship')
        ->and($round->toArray())->not->toHaveKey('secret')->toHaveKey('payload')
        ->and($round->toJson())->not->toContain('seed_word');
});

it('freezes content and solution once a round uses the puzzle', function () {
    $used = makePuzzle(Game::Quickfire);
    $round = Round::query()->create(['round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id, 'game' => Game::Quickfire, 'position' => 3]);
    RoundPuzzle::query()->create(['round_id' => $round->id, 'puzzle_id' => $used->id, 'position' => 1]);

    $content = $used->content;
    $content['question'] = 'Who won Euro 2020?';
    expect(fn () => $used->update(['content' => $content]))->toThrow(PuzzleLockedException::class)
        ->and(fn () => $used->fresh()?->update(['solution' => ['answer_index' => 0]]))->toThrow(PuzzleLockedException::class);

    // Same values in another key order is not an edit; status changes stay allowed (retiring it).
    $reordered = array_reverse($used->fresh()?->content ?? [], true);
    $used->fresh()?->update(['content' => $reordered, 'status' => PuzzleStatus::Retired]);
    expect($used->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($used->fresh()?->content['question'])->toBe('Who won Euro 2016?');

    $unused = makePuzzle(Game::Quickfire);
    $unused->update(['content' => $content]);
    expect($unused->fresh()?->content['question'])->toBe('Who won Euro 2020?');
});

/** An entity of $kind that a context can name or not, with the child columns its table needs. */
function contextEntity(EntityKind $kind, string $name): Entity
{
    $writer = app(EntityWriter::class);

    return match ($kind) {
        EntityKind::Competition => $writer->create($kind, $name, ['type' => CompetitionType::International]),
        EntityKind::Edition => $writer->create($kind, $name, ['competition_id' => contextEntity(EntityKind::Competition, "$name Cup")->id, 'season' => '2016']),
        EntityKind::NationalTeam => $writer->create($kind, $name, ['gender' => TeamGender::Men]),
        default => $writer->create($kind, $name),
    };
}

/**
 * @return list<array{int, PuzzleEntityRole}>
 */
function linksOf(Puzzle $puzzle): array
{
    return $puzzle->entityLinks()->orderBy('entity_id')->orderBy('role')->get()->map(fn ($l) => [$l->entity_id, $l->role])->all();
}

it('links a Quickfire puzzle to its context and nothing else, and one without a context to nothing', function () {
    $euros = contextEntity(EntityKind::Competition, 'UEFA European Championship');

    $with = makePuzzle(Game::Quickfire, [...validPuzzleData(Game::Quickfire), 'context_id' => $euros->id]);
    $without = makePuzzle(Game::Quickfire);

    expect(linksOf($with))->toBe([[$euros->id, PuzzleEntityRole::Context]])
        ->and($with->fresh()?->context?->id)->toBe($euros->id)
        ->and(linksOf($without))->toBe([]);
});

it('links the same entity as context and answer of one puzzle', function () {
    $ajax = contextEntity(EntityKind::Club, 'Ajax');
    $data = validPuzzleData(Game::StepByStep);
    $data['solution']['answer']['entity_id'] = $ajax->id;

    $puzzle = makePuzzle(Game::StepByStep, [...$data, 'context_id' => $ajax->id]);

    expect(linksOf($puzzle))->toBe([[$ajax->id, PuzzleEntityRole::Answer], [$ajax->id, PuzzleEntityRole::Context]]);
});

it('takes a competition, edition, club or national team as context', function (EntityKind $kind) {
    $context = contextEntity($kind, 'Context');

    $puzzle = makePuzzle(Game::Quickfire, [...validPuzzleData(Game::Quickfire), 'context_id' => $context->id]);

    expect(linksOf($puzzle))->toBe([[$context->id, PuzzleEntityRole::Context]]);
})->with([EntityKind::Competition, EntityKind::Edition, EntityKind::Club, EntityKind::NationalTeam]);

it('refuses a context of another kind or an unknown context', function (EntityKind|int $kind) {
    $id = $kind instanceof EntityKind ? contextEntity($kind, 'Context')->id : $kind;

    expect(fn () => makePuzzle(Game::Quickfire, [...validPuzzleData(Game::Quickfire), 'context_id' => $id]))
        ->toThrow(ValidationException::class)
        ->and(Puzzle::query()->count())->toBe(0);
})->with(['person' => EntityKind::Person, 'nation' => EntityKind::Nation, 'stadium' => EntityKind::Stadium, 'unknown id' => 999_999]);

it('rebuilds the links when only the context of a played puzzle changes, without locking it', function () {
    $euros = contextEntity(EntityKind::Competition, 'UEFA European Championship');
    $worldCup = contextEntity(EntityKind::Competition, 'FIFA World Cup');
    $played = makePuzzle(Game::Quickfire);
    $round = Round::query()->create(['round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id, 'game' => Game::Quickfire, 'position' => 3]);
    RoundPuzzle::query()->create(['round_id' => $round->id, 'puzzle_id' => $played->id, 'position' => 1]);

    $played->update(['context_id' => $euros->id]);
    expect(linksOf($played))->toBe([[$euros->id, PuzzleEntityRole::Context]]);

    $played->fresh()?->update(['context_id' => $worldCup->id]);
    expect(linksOf($played))->toBe([[$worldCup->id, PuzzleEntityRole::Context]]);

    $played->fresh()?->update(['context_id' => null]);
    expect(linksOf($played))->toBe([])
        ->and($played->fresh()?->roundPuzzles()->count())->toBe(1);
});

/** Puts the puzzle into a round, which freezes its content and solution. */
function playPuzzleOnce(Puzzle $puzzle): void
{
    $round = Round::query()->create(['round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id, 'game' => $puzzle->game, 'position' => 1]);
    RoundPuzzle::query()->create(['round_id' => $round->id, 'puzzle_id' => $puzzle->id, 'position' => 1]);
}

it('links every tag of a puzzle with role tag, next to its other links', function () {
    $ajax = contextEntity(EntityKind::Club, 'Ajax');
    $croatia = contextEntity(EntityKind::Nation, 'Croatia');
    $data = validPuzzleData(Game::Associations);
    $data['solution']['columns'][0]['answer']['entity_id'] = $ajax->id;

    $puzzle = makePuzzle(Game::Associations, [...$data, 'tags' => [$ajax->id, $croatia->id]]);
    $untagged = makePuzzle(Game::Associations);

    expect(linksOf($puzzle))->toBe([[$ajax->id, PuzzleEntityRole::Answer], [$ajax->id, PuzzleEntityRole::Tag], [$croatia->id, PuzzleEntityRole::Tag]])
        ->and($puzzle->fresh()?->tags)->toBe([$ajax->id, $croatia->id])
        ->and(linksOf($untagged))->toBe([])
        ->and($untagged->fresh()?->tags)->toBeNull();
});

it('changes the tags and difficulty of a played puzzle in place and rebuilds its tag links', function () {
    $ajax = contextEntity(EntityKind::Club, 'Ajax');
    $croatia = contextEntity(EntityKind::Nation, 'Croatia');
    $played = makePuzzle(Game::Associations, [...validPuzzleData(Game::Associations), 'difficulty' => 1, 'tags' => [$ajax->id]]);
    playPuzzleOnce($played);

    $played->fresh()?->update(['tags' => [$croatia->id]]);
    expect(linksOf($played))->toBe([[$croatia->id, PuzzleEntityRole::Tag]]);

    $played->fresh()?->update(['difficulty' => 2]);
    expect($played->fresh()?->difficulty)->toBe(2)
        ->and(linksOf($played))->toBe([[$croatia->id, PuzzleEntityRole::Tag]]);

    $played->fresh()?->update(['tags' => null]);
    expect(linksOf($played))->toBe([])
        ->and($played->fresh()?->roundPuzzles()->count())->toBe(1)
        ->and(Puzzle::query()->count())->toBe(1);
});

it('refuses tags that are not a list of different stored entity ids', function (Closure $tags) {
    $id = contextEntity(EntityKind::Club, 'Ajax')->id;

    expect(fn () => makePuzzle(Game::Associations, [...validPuzzleData(Game::Associations), 'tags' => $tags($id)]))
        ->toThrow(ValidationException::class)
        ->and(Puzzle::query()->count())->toBe(0);
})->with([
    'id 0' => [fn (int $id) => [0]],
    'a text' => [fn (int $id) => ['x']],
    'an id twice' => [fn (int $id) => [$id, $id]],
    'an object' => [fn (int $id) => ['a' => $id]],
]);
