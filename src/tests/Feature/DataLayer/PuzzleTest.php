<?php

use App\Catalogue\EntityWriter;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleEntityRole;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\RoundSetKind;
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

it('never serialises a puzzle solution or a round secret', function () {
    $puzzle = makePuzzle(Game::Quickfire);
    $round = Round::query()->create([
        'round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id,
        'game' => Game::LongestWord, 'position' => 1,
        'payload' => ['letters' => mb_str_split('ACADEMYOAEDR')], 'secret' => ['seed_word' => 'ACADEMY', 'best_word' => 'ACADEMY'],
    ]);

    expect($puzzle->toArray())->not->toHaveKey('solution')->toHaveKey('content')
        ->and($puzzle->toJson())->not->toContain('answer_index')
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
