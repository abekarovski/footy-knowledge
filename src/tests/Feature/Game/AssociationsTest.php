<?php

use App\Enums\Game;
use App\Game\Rounds\AssociationsRound;
use App\Models\Guess;
use App\Models\Play;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    $this->puzzle = puzzleOf($this->id, Game::Associations);
    $this->clues = fn (string $l) => collect($this->puzzle->content['columns'])->firstWhere('key', $l)['clues'];
    $this->answer = fn (string $l) => collect($this->puzzle->solution['columns'])->firstWhere('key', $l)['answer'];
    $this->final = $this->puzzle->solution['final'];
});

function as_(array $game): array
{
    return $game['rounds']['associations'];
}

it('opens a field and lowers its column worth from the second field on', function () {
    $view = as_(play($this->id, 'associations/open', ['field' => 'B2'])->assertOk()->json())['view'];
    expect($view['fields'])->toEqual([['id' => 'B2', 'text' => ($this->clues)('B')[1]]])
        ->and($view['worth'])->toBe(['A' => 5, 'B' => 5, 'C' => 5, 'D' => 5, 'F' => 30]);

    $view = as_(play($this->id, 'associations/open', ['field' => 'B4'])->assertOk()->json())['view'];
    expect($view['worth']['B'])->toBe(4);
    play($this->id, 'associations/open', ['field' => 'B2'])->assertConflict();
    play($this->id, 'associations/open', ['field' => 'E1'])->assertUnprocessable();
});

it('never values a column below 2', function () {
    foreach (['A1', 'A2', 'A3', 'A4'] as $f) {
        $game = play($this->id, 'associations/open', ['field' => $f])->json();
    }
    expect(as_($game)['view']['worth']['A'])->toBe(2);
});

it('scores a solved column by its worth and reveals it', function () {
    play($this->id, 'associations/open', ['field' => 'C1']);
    play($this->id, 'associations/open', ['field' => 'C3']);
    $alias = aliasesOf(($this->answer)('C')['entity_id'])[0];
    $round = as_(play($this->id, 'associations/guess', ['target' => 'C', 'guess' => $alias])->assertOk()->json());

    $column = collect($round['view']['columns'])->firstWhere('letter', 'C');
    $text = ($this->answer)('C')['text'];
    expect($round['score'])->toBe(4)
        ->and($column['solved'])->toBe('ok')
        ->and($column['solution'])->toBe($text)
        ->and($column['clues'])->toBe(($this->clues)('C'))
        ->and($round['view']['message'])->toBe("Right, it’s {$text}! +4.")
        ->and($round['view']['worth'])->toBe(['A' => 5, 'B' => 5, 'D' => 5, 'F' => 25]);

    expect(Guess::query()->sole())->target->toBe('C')->accepted->toBeTrue()->points->toBe(4);

    play($this->id, 'associations/open', ['field' => 'C2'])->assertConflict();
    play($this->id, 'associations/guess', ['target' => 'C', 'guess' => 'x'])->assertConflict();
});

it('lists wrong guesses, newest first, at most 12', function () {
    foreach (range(1, 14) as $i) {
        $game = play($this->id, 'associations/guess', ['target' => 'A', 'guess' => "wrong {$i}"])->assertOk()->json();
    }
    $view = as_($game)['view'];

    expect($view['tried'])->toHaveCount(12)
        ->and($view['tried'][0])->toEqual(['target' => 'A', 'guess' => 'wrong 14'])
        ->and($view['message'])->toBe('“wrong 14” is wrong.')
        ->and(as_($game)['score'])->toBe(0)
        ->and(Guess::query()->count())->toBe(14);
});

it('scores the final 10 plus 5 per unsolved column and reveals everything', function () {
    play($this->id, 'associations/guess', ['target' => 'A', 'guess' => ($this->answer)('A')['text']]);
    $game = play($this->id, 'associations/guess', ['target' => 'F', 'guess' => $this->final['text']])->assertOk()->json();
    $round = as_($game);

    expect($round['score'])->toBe(5 + 25)
        ->and($round['completed'])->toBeTrue()
        ->and($round['view']['final'])->toBe(['result' => 'ok', 'connection' => $this->final['text']])
        ->and(array_column($round['view']['columns'], 'solved'))->toBe(['ok', 'ok', 'ok', 'ok'])
        ->and(array_column($round['view']['columns'], 'solution'))->toBe(array_map(fn ($c) => $c['answer']['text'], $this->puzzle->solution['columns']))
        ->and($round['view']['worth'])->toBeNull()
        ->and($round['view']['message'])->toBe('Final answer: +25.');

    expect(Guess::query()->where('target', 'F')->sole())->accepted->toBeTrue()->points->toBe(25);
    play($this->id, 'associations/open', ['field' => 'B1'])->assertConflict();
});

it('accepts a final answer by its key groups', function () {
    $guess = implode(' ', array_map(fn (array $g) => mb_trim($g[0]), $this->final['keyword_groups']));
    expect(as_(play($this->id, 'associations/guess', ['target' => 'F', 'guess' => $guess])->json())['score'])->toBe(30);
});

it('reveals everything for no points on give up', function () {
    play($this->id, 'associations/guess', ['target' => 'D', 'guess' => ($this->answer)('D')['text']]);
    $round = as_(play($this->id, 'associations/give-up')->assertOk()->json());

    expect($round['score'])->toBe(5)
        ->and(array_column($round['view']['columns'], 'solved'))->toBe(['miss', 'miss', 'miss', 'ok'])
        ->and($round['view']['final']['result'])->toBe('miss')
        ->and($round['view']['final']['connection'])->toBe($this->final['text'])
        ->and($round['view']['message'])->toBe('No points for the unsolved parts.');
    play($this->id, 'associations/give-up')->assertConflict();
});

it('validates the input', function () {
    play($this->id, 'associations/guess', ['target' => 'E', 'guess' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('target');
    play($this->id, 'associations/guess', ['target' => 'A'])->assertUnprocessable()->assertJsonValidationErrors('guess');
    play($this->id, 'associations/open', [])->assertUnprocessable()->assertJsonValidationErrors('field');
});

it('does not pick the previous round set\'s puzzle again while another is published', function () {
    $previous = Play::query()->findOrFail($this->id)->roundSet;

    foreach (range(1, 10) as $i) {
        expect(app(AssociationsRound::class)->prepare(null, $previous)['puzzle_ids'])
            ->toHaveCount(1)
            ->not->toContain($this->puzzle->id);
    }
});
