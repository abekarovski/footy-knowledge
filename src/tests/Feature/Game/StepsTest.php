<?php

use App\Enums\Game;
use App\Enums\PuzzleStatus;
use App\Game\NoContentException;
use App\Game\Rounds\StepsRound;
use App\Models\Guess;
use App\Models\Play;
use App\Models\Puzzle;
use App\Support\AnswerMatcher;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    $this->puzzle = puzzleOf($this->id, Game::StepByStep);
    $this->clues = $this->puzzle->content['steps'];
    $this->answer = $this->puzzle->solution['answer']['text'];
    $this->aliases = aliasesOf($this->puzzle->solution['answer']['entity_id']);
});

function st(array $game): array
{
    return $game['rounds']['steps'];
}

it('opens one clue per step, worth 20 down to 8', function () {
    $view = st($this->game)['view'];
    expect($view['step'])->toBe(1)->and($view['steps'])->toBe(7)->and($view['worth'])->toBe(20)
        ->and($view['step_points'])->toBe([20, 18, 16, 14, 12, 10, 8])
        ->and($view['clues'])->toBe([$this->clues[0]]);

    $view = st(play($this->id, 'steps/next')->assertOk()->json())['view'];
    expect($view['step'])->toBe(2)->and($view['worth'])->toBe(18)->and($view['clues'])->toBe(array_slice($this->clues, 0, 2));
});

it('scores a right guess by its step and reveals the answer', function () {
    play($this->id, 'steps/next');
    $round = st(play($this->id, 'steps/guess', ['guess' => mb_strtoupper($this->answer)])->assertOk()->json());

    expect($round['score'])->toBe(18)->and($round['completed'])->toBeTrue()
        ->and($round['view']['win'])->toBeTrue()
        ->and($round['view']['answer'])->toBe($this->answer)
        ->and($round['view']['clues'])->toBe($this->clues);

    $guess = Guess::query()->sole();
    expect($guess->target)->toBe('step:2')->and($guess->accepted)->toBeTrue()->and($guess->points)->toBe(18)
        ->and($guess->input_norm)->toBe(App\Support\TextNormalizer::norm($this->answer));
});

it('accepts every alias of the answer entity', function () {
    // Every new game must draw this puzzle.
    Puzzle::query()->where('game', Game::StepByStep)->whereKeyNot($this->puzzle->id)
        ->update(['status' => PuzzleStatus::Retired]);
    expect($this->aliases)->not->toBeEmpty();
    foreach ($this->aliases as $alias) {
        $game = startGame();
        expect(st(play($game['id'], 'steps/guess', ['guess' => $alias])->json())['score'])->toBe(20);
    }
});

it('accepts the puzzle\'s extra aliases', function () {
    $solution = $this->puzzle->solution;
    $solution['extra_aliases'] = ['The Bald Genius'];
    // The round already uses the puzzle, so the edit is a new puzzle; this test writes the row directly.
    Puzzle::query()->whereKey($this->puzzle->id)->update(['solution' => json_encode($solution)]);

    expect(st(play($this->id, 'steps/guess', ['guess' => 'the bald genius'])->json())['score'])->toBe(20);
});

it('forgives a typo', function () {
    $alias = collect($this->aliases)->sortByDesc(fn ($a) => mb_strlen($a))->first();
    $typo = mb_substr($alias, 0, -1);
    expect(st(play($this->id, 'steps/guess', ['guess' => $typo])->json())['score'])->toBe(20);
});

it('allows one guess per step and lists wrong guesses', function () {
    $round = st(play($this->id, 'steps/guess', ['guess' => '  Somebody Else  '])->assertOk()->json());
    expect($round['view']['tried'])->toBe(['Somebody Else'])->and($round['view']['guessed_this_step'])->toBeTrue();
    expect(Guess::query()->sole())->target->toBe('step:1')->accepted->toBeFalse()->points->toBe(0);

    play($this->id, 'steps/guess', ['guess' => $this->answer])->assertConflict();
    expect(st(play($this->id, 'steps/next')->json())['view']['guessed_this_step'])->toBeFalse();
});

it('ends with 0 after a wrong guess on step 7', function () {
    setState($this->id, Game::StepByStep, ['step' => 7]);
    play($this->id, 'steps/next')->assertConflict();
    $round = st(play($this->id, 'steps/guess', ['guess' => 'nobody'])->assertOk()->json());

    expect($round['completed'])->toBeTrue()->and($round['score'])->toBe(0)->and($round['view']['answer'])->toBe($this->answer);
});

it('allows giving up only on step 7', function () {
    play($this->id, 'steps/give-up')->assertConflict();
    setState($this->id, Game::StepByStep, ['step' => 7]);

    $round = st(play($this->id, 'steps/give-up')->assertOk()->json());
    expect($round['completed'])->toBeTrue()->and($round['score'])->toBe(0)->and($round['view']['win'])->toBeFalse();
    play($this->id, 'steps/guess', ['guess' => $this->answer])->assertConflict();
});

it('refuses an empty guess', function () {
    play($this->id, 'steps/guess', ['guess' => '   '])->assertUnprocessable();
    play($this->id, 'steps/guess', ['guess' => '!!!'])->assertUnprocessable()->assertJsonPath('message', 'Type a guess.');
    expect(Guess::query()->count())->toBe(0);
});

it('picks another puzzle than the previous round set\'s when one is published, else the same one', function () {
    // The round set of the game started above holds $this->puzzle; the content has one more Step by Step puzzle.
    $previous = Play::query()->findOrFail($this->id)->roundSet;
    $others = Puzzle::query()->where('game', Game::StepByStep)->where('status', PuzzleStatus::Published)
        ->whereKeyNot($this->puzzle->id)->pluck('id')->all();
    expect($others)->toHaveCount(1);

    foreach (range(1, 20) as $attempt) {
        expect(app(StepsRound::class)->prepare(null, $previous)['puzzle_ids'])->toBe($others);
    }

    Puzzle::query()->whereKey($others)->update(['status' => PuzzleStatus::Retired]);
    expect(app(StepsRound::class)->prepare(null, $previous)['puzzle_ids'])->toBe([$this->puzzle->id]);
});

/** A StepsRound with a seeded random source. */
function seededSteps(string $seed = 'steps-mix'): StepsRound
{
    return new StepsRound(app(AnswerMatcher::class), new Randomizer(new Xoshiro256StarStar(hash('sha256', $seed, true))));
}

it('reads the difficulty mix from config: easy 50, medium 35, hard 15', function () {
    expect(config('game.steps.mix'))->toBe([1 => 50, 2 => 35, 3 => 15]);
});

it('draws a level by its weight over a fixed number of draws', function () {
    $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', 'level-mix', true)));
    $counts = [1 => 0, 2 => 0, 3 => 0];
    foreach (range(1, 10000) as $draw) {
        $counts[StepsRound::level($random, config('game.steps.mix'), [1, 2, 3])]++;
    }

    expect($counts[1])->toBeBetween(4800, 5200)
        ->and($counts[2])->toBeBetween(3300, 3700)
        ->and($counts[3])->toBeBetween(1350, 1650);
});

it('leaves a level without a puzzle out of the draw and renormalises the weights', function () {
    $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', 'level-gap', true)));
    $counts = [1 => 0, 2 => 0, 3 => 0];
    foreach (range(1, 10000) as $draw) {
        $counts[StepsRound::level($random, config('game.steps.mix'), [1, 3])]++;
    }

    // 50 : 15 of 65.
    expect($counts[2])->toBe(0)
        ->and($counts[1])->toBeBetween(7500, 7850)
        ->and($counts[3])->toBeBetween(2150, 2500);
    expect(StepsRound::level($random, config('game.steps.mix'), [3]))->toBe(3)
        ->and(StepsRound::level($random, config('game.steps.mix'), []))->toBeNull()
        ->and(StepsRound::level($random, [1 => 50, 2 => 0, 3 => 0], [2, 3]))->toBeNull();
});

it('picks the puzzle of a drawn level, by the weights, over a fixed number of rounds', function () {
    $easy = $this->puzzle;
    $hard = Puzzle::query()->where('game', Game::StepByStep)->whereKeyNot($easy->id)->sole();
    Puzzle::query()->whereKey($easy->id)->update(['difficulty' => 1]);
    Puzzle::query()->whereKey($hard->id)->update(['difficulty' => 3]);

    $round = seededSteps();
    $counts = [$easy->id => 0, $hard->id => 0];
    foreach (range(1, 400) as $draw) {
        $counts[$round->prepare()['puzzle_ids'][0]]++;
    }

    // 50 : 15 of 65 is 77 % easy.
    expect($counts[$easy->id])->toBeBetween(280, 335)->and($counts[$hard->id])->toBeBetween(65, 120);
});

it('counts a puzzle without a difficulty as medium and draws only levels that have a puzzle', function () {
    $other = Puzzle::query()->where('game', Game::StepByStep)->whereKeyNot($this->puzzle->id)->sole();
    Puzzle::query()->whereKey($this->puzzle->id)->update(['difficulty' => null]);
    Puzzle::query()->whereKey($other->id)->update(['difficulty' => 2]);

    $round = seededSteps();
    $ids = [];
    foreach (range(1, 40) as $draw) {
        $ids[] = $round->prepare()['puzzle_ids'][0];
    }
    expect(array_unique($ids))->toContain($this->puzzle->id, $other->id);

    // Only hard puzzles are left: the empty easy and medium levels are never drawn.
    Puzzle::query()->where('game', Game::StepByStep)->update(['difficulty' => 3]);
    foreach (range(1, 20) as $draw) {
        expect($round->prepare()['puzzle_ids'])->toHaveCount(1);
    }
});

it('falls back to a level the puzzles have when the mix weighs none of them, reproducibly for a seed', function () {
    $other = Puzzle::query()->where('game', Game::StepByStep)->whereKeyNot($this->puzzle->id)->sole();
    Puzzle::query()->whereKey($this->puzzle->id)->update(['difficulty' => 2]);
    Puzzle::query()->whereKey($other->id)->update(['difficulty' => 3]);
    config(['game.steps.mix' => [1 => 50, 2 => 0, 3 => 0]]);

    $draw = function (string $seed): array {
        $round = seededSteps($seed);

        return array_map(fn () => $round->prepare()['puzzle_ids'][0], range(1, 30));
    };

    expect($draw('fallback'))->toBe($draw('fallback'))
        ->and(array_unique($draw('fallback')))->toContain($this->puzzle->id, $other->id);
});

it('applies the scope before the draw and the Rematch exclusion with a level', function () {
    $other = Puzzle::query()->where('game', Game::StepByStep)->whereKeyNot($this->puzzle->id)->sole();
    Puzzle::query()->whereKey($this->puzzle->id)->update(['difficulty' => 1]);
    Puzzle::query()->whereKey($other->id)->update(['difficulty' => 3]);
    $previous = Play::query()->findOrFail($this->id)->roundSet;

    // The previous set holds the easy puzzle, so only the hard one is eligible, whatever the weights.
    $round = seededSteps();
    foreach (range(1, 20) as $draw) {
        expect($round->prepare(null, $previous)['puzzle_ids'])->toBe([$other->id]);
    }

    // Every puzzle excluded: the pick is made again from all of them.
    Puzzle::query()->whereKey($other->id)->update(['status' => PuzzleStatus::Retired]);
    expect($round->prepare(null, $previous)['puzzle_ids'])->toBe([$this->puzzle->id]);

    // No puzzle at all: today's message.
    Puzzle::query()->whereKey($this->puzzle->id)->update(['status' => PuzzleStatus::Retired]);
    expect(fn () => $round->prepare())->toThrow(NoContentException::class, 'No published Step by Step puzzle: run the database seeder.');
});

it('never sends the answer, difficulty, tags or solution of a Step by Step round before it is revealed', function () {
    Puzzle::query()->whereKey($this->puzzle->id)->update([
        'difficulty' => 2,
        'tags' => json_encode(['Q123456789']),
    ]);

    $json = $this->getJson("/api/games/{$this->id}")->assertOk()->json();
    $round = $json['rounds']['steps'];
    expect($round['view']['answer'])->toBeNull()
        ->and($round['view']['clues'])->toBe([$this->clues[0]])
        ->and($round['view'])->not->toHaveKeys(['difficulty', 'tags', 'solution', 'extra_aliases', 'fact', 'rank', 'type'])
        ->and($round['view']['clues'][0])->toBeString();

    // The whole game answer, the other rounds' own fields aside: no Step by Step puzzle field appears in it.
    $text = json_encode($round);
    expect($text)->not->toContain('"difficulty"')->not->toContain('"tags"')->not->toContain('"solution"')
        ->not->toContain('"fact"')->not->toContain('"rank"')->not->toContain('"type"')
        ->not->toContain('extra_aliases')->not->toContain('Q123456789')
        ->not->toContain(json_encode($this->answer))
        ->not->toContain($this->clues[1]);
});
