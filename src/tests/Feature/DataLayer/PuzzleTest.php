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
    'difficulty 4' => [Game::Quickfire, function (array &$d) {
        $d['difficulty'] = 4;
    }],
    'difficulty 0' => [Game::Quickfire, function (array &$d) {
        $d['difficulty'] = 0;
    }],
    'tags not a list' => [Game::Quickfire, function (array &$d) {
        $d['tags'] = ['club' => 'Q81888'];
    }],
    'tag not a QID' => [Game::Quickfire, function (array &$d) {
        $d['tags'] = ['Ajax'];
    }],
    'tag twice' => [Game::Quickfire, function (array &$d) {
        $d['tags'] = ['Q81888', 'Q81888'];
    }],
]);

it('keeps a difficulty of 1 to 3 and a list of QID tags', function (int $difficulty) {
    $puzzle = makePuzzle(Game::Quickfire, [...validPuzzleData(Game::Quickfire), 'difficulty' => $difficulty, 'tags' => ['Q81888', 'Q9617']])->fresh();

    expect($puzzle?->difficulty)->toBe($difficulty)
        ->and($puzzle?->tags)->toBe(['Q81888', 'Q9617']);
})->with([1, 2, 3]);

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

it('never serialises a puzzle solution, its context, difficulty or tags, or a round secret', function () {
    $euros = app(EntityWriter::class)->create(EntityKind::Competition, 'UEFA European Championship', ['type' => CompetitionType::International]);
    $puzzle = makePuzzle(Game::Quickfire, [...validPuzzleData(Game::Quickfire), 'context_id' => $euros->id, 'difficulty' => 2, 'tags' => ['Q990002']]);
    $puzzle->load('context');
    $round = Round::query()->create([
        'round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id,
        'game' => Game::LongestWord, 'position' => 1,
        'payload' => ['letters' => mb_str_split('ACADEMYOAEDR')], 'secret' => ['seed_word' => 'ACADEMY', 'best_word' => 'ACADEMY'],
    ]);

    expect($puzzle->relationLoaded('context'))->toBeTrue()
        ->and($puzzle->toArray())->not->toHaveKey('solution')->not->toHaveKey('context_id')->not->toHaveKey('context')->toHaveKey('content')
        ->and($puzzle->toJson())->not->toContain('answer_index')
        ->and($puzzle->toJson())->not->toContain('UEFA European Championship')
        ->and($puzzle->toArray())->not->toHaveKey('difficulty')->not->toHaveKey('tags')
        ->and($puzzle->toJson())->not->toContain('Q990002')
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

/** A stored entity with this Wikidata QID. */
function qidEntity(EntityKind $kind, string $name, string $qid): Entity
{
    $entity = contextEntity($kind, $name);
    $entity->update(['wikidata_qid' => $qid]);

    return $entity;
}

/**
 * A valid Step by Step puzzle whose answer is $answer, with $attributes.
 *
 * @param  array<string, mixed>  $attributes
 */
function taggedPuzzle(Entity $answer, array $attributes): Puzzle
{
    $data = validPuzzleData(Game::StepByStep);
    $data['solution']['answer']['entity_id'] = $answer->id;

    return makePuzzle(Game::StepByStep, [...$data, ...$attributes]);
}

it('links a tag row per QID of tags next to the answer, which has both rows', function () {
    $ajax = qidEntity(EntityKind::Club, 'Ajax', 'Q81888');
    $netherlands = qidEntity(EntityKind::Nation, 'Netherlands', 'Q55');

    $puzzle = taggedPuzzle($ajax, ['difficulty' => 1, 'tags' => ['Q81888', 'Q55']]);

    expect($puzzle->fresh()?->tags)->toBe(['Q81888', 'Q55'])
        ->and($puzzle->fresh()?->difficulty)->toBe(1)
        ->and(linksOf($puzzle))->toBe([
            [$ajax->id, PuzzleEntityRole::Answer], [$ajax->id, PuzzleEntityRole::Tag], [$netherlands->id, PuzzleEntityRole::Tag],
        ]);
});

it('rebuilds the tag rows when only the tags of a played puzzle change, without locking it', function () {
    $ajax = qidEntity(EntityKind::Club, 'Ajax', 'Q81888');
    $netherlands = qidEntity(EntityKind::Nation, 'Netherlands', 'Q55');
    $played = taggedPuzzle($ajax, ['tags' => ['Q81888']]);
    $round = Round::query()->create(['round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id, 'game' => Game::StepByStep, 'position' => 4]);
    RoundPuzzle::query()->create(['round_id' => $round->id, 'puzzle_id' => $played->id, 'position' => 1]);

    $played->fresh()?->update(['tags' => ['Q55']]);
    expect(linksOf($played))->toBe([[$ajax->id, PuzzleEntityRole::Answer], [$netherlands->id, PuzzleEntityRole::Tag]]);

    $played->fresh()?->update(['tags' => null]);
    expect(linksOf($played))->toBe([[$ajax->id, PuzzleEntityRole::Answer]])
        ->and($played->fresh()?->roundPuzzles()->count())->toBe(1);
});

it('refuses Step by Step tags that are not a list of different QIDs', function (mixed $tags) {
    $ajax = qidEntity(EntityKind::Club, 'Ajax', 'Q81888');

    expect(fn () => taggedPuzzle($ajax, ['tags' => $tags]))->toThrow(ValidationException::class)
        ->and(Puzzle::query()->count())->toBe(0);
})->with([
    'a duplicate' => [['Q81888', 'Q81888']],
    'an entity id' => [['Q81888', 5]],
    'a null' => [['Q81888', null]],
    'an object' => [['answer' => 'Q81888']],
    'a text' => ['Q81888'],
]);

it('never serialises a puzzle\'s difficulty, tags or entity links', function () {
    $ajax = qidEntity(EntityKind::Club, 'Ajax', 'Q81888');
    $puzzle = taggedPuzzle($ajax, ['difficulty' => 2, 'tags' => ['Q81888']]);

    foreach ([$puzzle, $puzzle->fresh()?->load('entityLinks')] as $model) {
        expect($model?->toArray())->not->toHaveKey('solution')->not->toHaveKey('difficulty')->not->toHaveKey('tags')
            ->not->toHaveKey('entity_links')->toHaveKey('content')
            ->and($model?->toJson())->not->toContain('difficulty')->not->toContain('"tag');
    }
});
