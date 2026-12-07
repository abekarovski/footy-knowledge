<?php

use App\Enums\Game;
use App\Models\Guess;
use App\Models\PlayRound;
use App\Models\User;
use Illuminate\Support\Carbon;

beforeEach(function () {
    seedContent();
    $this->travelTo(Carbon::parse('2026-12-07 10:00:00'));
    $this->game = startGame();
    $this->id = $this->game['id'];
});

afterEach(function () {
    Carbon::setTestNow();
});

dataset('round timer games', ['connections', 'quickfire', 'steps', 'associations']);

function rtGame(string $key): Game
{
    return match ($key) {
        'connections' => Game::Connections,
        'quickfire' => Game::Quickfire,
        'steps' => Game::StepByStep,
        'associations' => Game::Associations,
    };
}

/** @return array<string, mixed> the round of a game JSON */
function rtRound(array $game, string $key): array
{
    return $game['rounds'][$key];
}

/** The game as GET /api/games/{id} reads it. */
function rtRead(int $id): array
{
    return test()->getJson("/api/games/{$id}")->assertOk()->json();
}

/** A move of the game that is accepted while its round is open, and changes the round. */
function rtMove(int $id, string $key): Illuminate\Testing\TestResponse
{
    return match ($key) {
        'connections' => play($id, 'connections/match', [
            'left_id' => 0,
            'right_id' => playRoundOf($id, Game::Connections)->round->secret['tokens'][0],
        ]),
        'quickfire' => play($id, 'quickfire/answer', ['index' => 0, 'option' => 0]),
        'steps' => play($id, 'steps/guess', ['guess' => 'zzzz not an answer']),
        'associations' => play($id, 'associations/open', ['field' => 'A1']),
    };
}

/**
 * Plays the scoring moves of a game and returns the points they are worth.
 */
function rtScore(int $id, string $key): int
{
    switch ($key) {
        case 'connections':
            // One right link: 2 points.
            $token = playRoundOf($id, Game::Connections)->round->secret['tokens'][0];
            play($id, 'connections/match', ['left_id' => 0, 'right_id' => $token])->assertOk();

            return 2;
        case 'quickfire':
            // One right answer (+10) and one wrong one (-5).
            $puzzles = puzzlesOf($id, Game::Quickfire);
            play($id, 'quickfire/answer', ['index' => 0, 'option' => $puzzles[0]->solution['answer_index']])->assertOk();
            play($id, 'quickfire/answer', ['index' => 1, 'option' => ($puzzles[1]->solution['answer_index'] + 1) % 4])->assertOk();

            return 5;
        case 'steps':
            // One wrong guess: 0 points.
            play($id, 'steps/guess', ['guess' => 'zzzz not an answer'])->assertOk();

            return 0;
        case 'associations':
            // One right column with no field opened: 5 points.
            $column = collect(puzzleOf($id, Game::Associations)->solution['columns'])->firstWhere('key', 'A');
            $alias = aliasesOf($column['answer']['entity_id'])[0];
            play($id, 'associations/guess', ['target' => 'A', 'guess' => $alias])->assertOk();

            return 5;
    }
}

it('has 60 seconds in the config of every game', function () {
    foreach (['longest_word', 'connections', 'quickfire', 'steps', 'associations'] as $key) {
        expect(config("game.{$key}.seconds"))->toBe(60)
            ->and(config("game.{$key}.grace_seconds"))->toBe(3);
    }
});

it('starts the clock of a round with start and reads the seconds from the config', function (string $key) {
    $now = now()->getTimestampMs();

    $round = rtRound(play($this->id, "{$key}/start")->assertOk()->json(), $key);
    expect($round['view']['play_ends_at'])->toBe($now + 60_000)
        ->and($round['view']['seconds'])->toBe(60)
        ->and($round['view']['timed_out'])->toBeFalse()
        ->and($round['completed'])->toBeFalse();

    $second = startGame();
    config(["game.{$key}.seconds" => 30]);
    $round = rtRound(play($second['id'], "{$key}/start")->assertOk()->json(), $key);
    expect($round['view']['play_ends_at'])->toBe($now + 30_000)
        ->and($round['view']['seconds'])->toBe(30);
})->with('round timer games');

it('keeps the clock on a second start and answers start on a completed round unchanged', function (string $key) {
    $first = rtRound(play($this->id, "{$key}/start")->assertOk()->json(), $key);

    $this->travel(10)->seconds();
    $again = rtRound(play($this->id, "{$key}/start")->assertOk()->json(), $key);
    expect($again['view']['play_ends_at'])->toBe($first['view']['play_ends_at']);

    $this->travel(53)->seconds();
    $closed = rtRead($this->id);
    $after = rtRound(play($this->id, "{$key}/start")->assertOk()->json(), $key);
    expect($after['completed'])->toBeTrue()
        ->and($after['view'])->toBe(rtRound($closed, $key)['view']);
})->with('round timer games');

it('starts the clock with the first move when no start came', function () {
    $now = now()->getTimestampMs();

    $round = rtRound(play($this->id, 'quickfire/answer', ['index' => 0, 'option' => 0])->assertOk()->json(), 'quickfire');

    expect($round['view']['play_ends_at'])->toBe($now + 60_000);
});

it('has no clock on a new game and closes nothing while no round was started', function () {
    foreach (['connections', 'quickfire', 'steps', 'associations'] as $key) {
        expect(rtRound($this->game, $key)['view']['play_ends_at'])->toBeNull()
            ->and(rtRound($this->game, $key)['view']['timed_out'])->toBeFalse();
    }

    $this->travel(10)->minutes();
    $game = rtRead($this->id);

    foreach (['connections', 'quickfire', 'steps', 'associations'] as $key) {
        expect(rtRound($game, $key)['completed'])->toBeFalse()
            ->and(rtRound($game, $key)['view']['timed_out'])->toBeFalse();
    }
    expect($game['rounds']['longest_word']['view']['phase'])->toBe('pick')
        ->and($game['status'])->toBe('in_progress');
});

it('accepts a move 59 seconds after the start and scores it as before', function () {
    play($this->id, 'quickfire/start')->assertOk();
    $this->travel(59)->seconds();
    $puzzle = puzzlesOf($this->id, Game::Quickfire)[0];

    $round = rtRound(play($this->id, 'quickfire/answer', ['index' => 0, 'option' => $puzzle->solution['answer_index']])->assertOk()->json(), 'quickfire');

    expect($round['score'])->toBe(10)
        ->and(Guess::query()->count())->toBe(1);
});

it('accepts a move 62 seconds after the start, inside the grace, and scores it', function (string $key) {
    play($this->id, "{$key}/start")->assertOk();
    $this->travel(62)->seconds();

    rtMove($this->id, $key)->assertOk();

    expect(playRoundOf($this->id, rtGame($key))->state['timed_out'] ?? false)->toBeFalse();
})->with('round timer games');

it('does not close a round before the grace is over', function () {
    play($this->id, 'quickfire/start')->assertOk();
    $this->travel(62)->seconds();

    $round = rtRound(rtRead($this->id), 'quickfire');

    expect($round['completed'])->toBeFalse()
        ->and($round['view']['timed_out'])->toBeFalse()
        ->and($round['view']['play_ends_at'])->toBe(now()->getTimestampMs() - 2_000);
});

it('accepts a Quickfire answer 62 seconds after the start and scores it', function () {
    play($this->id, 'quickfire/start')->assertOk();
    $this->travel(62)->seconds();
    $puzzle = puzzlesOf($this->id, Game::Quickfire)[0];

    $round = rtRound(play($this->id, 'quickfire/answer', ['index' => 0, 'option' => $puzzle->solution['answer_index']])->assertOk()->json(), 'quickfire');

    expect($round['score'])->toBe(10)->and(Guess::query()->count())->toBe(1);
});

it('refuses a move 63 seconds after the start and writes nothing', function (string $key) {
    play($this->id, "{$key}/start")->assertOk();
    $this->travel(63)->seconds();
    $guesses = Guess::query()->count();

    rtMove($this->id, $key)->assertConflict()->assertExactJson(['message' => 'The round is over.']);

    $playRound = playRoundOf($this->id, rtGame($key));
    expect(Guess::query()->count())->toBe($guesses)
        ->and($playRound->score)->toBe(0)
        ->and($playRound->finished_at)->not->toBeNull()
        ->and($playRound->state['timed_out'])->toBeTrue();
})->with('round timer games');

it('closes a round on its clock with the points earned before it', function (string $key) {
    play($this->id, "{$key}/start")->assertOk();
    $this->travel(5)->seconds();
    $points = rtScore($this->id, $key);

    $this->travel(58)->seconds();
    $round = rtRound(rtRead($this->id), $key);

    expect($round['completed'])->toBeTrue()
        ->and($round['view']['done'])->toBeTrue()
        ->and($round['view']['timed_out'])->toBeTrue()
        ->and($round['score'])->toBe($points)
        ->and(playRoundOf($this->id, rtGame($key))->score)->toBe($points);
})->with('round timer games');

it('shows a round closed by the clock as its own give up does', function () {
    foreach (['connections', 'quickfire', 'steps', 'associations'] as $key) {
        play($this->id, "{$key}/start")->assertOk();
    }
    $puzzle = puzzleOf($this->id, Game::Quickfire);
    play($this->id, 'quickfire/answer', ['index' => 0, 'option' => $puzzle->solution['answer_index']])->assertOk();
    $next = puzzlesOf($this->id, Game::Quickfire)[1];

    $this->travel(63)->seconds();
    $game = rtRead($this->id);

    $connections = rtRound($game, 'connections')['view'];
    expect($connections['solution'])->not->toBeNull();
    foreach ($connections['left'] as $left) {
        expect($left['result'])->toBe('miss');
    }

    $steps = rtRound($game, 'steps')['view'];
    expect($steps['answer'])->toBe(puzzleOf($this->id, Game::StepByStep)->solution['answer']['text'])
        ->and($steps['clues'])->toHaveCount(7);

    $associations = rtRound($game, 'associations')['view'];
    expect($associations['final']['result'])->toBe('miss')
        ->and($associations['final']['connection'])->not->toBeNull()
        ->and($associations['message'])->toBe('Time is up. No points for the unsolved parts.')
        ->and(collect($associations['columns'])->pluck('solved')->all())->toBe(['miss', 'miss', 'miss', 'miss']);

    $quickfire = rtRound($game, 'quickfire')['view'];
    expect($quickfire['question'])->toBeNull()
        ->and($quickfire['options'])->toBeNull()
        ->and($quickfire['answers'])->toHaveCount(1)
        ->and(json_encode(rtRound($game, 'quickfire')))->not->toContain($next->content['question']);
});

it('leaks no answer data while a round runs or after it closed', function () {
    foreach (['connections', 'quickfire', 'steps', 'associations'] as $key) {
        play($this->id, "{$key}/start")->assertOk();
    }
    $forbidden = ['"secret"', '"right_order"', '"tokens"', '"answer_index"', '"extra_aliases"', '"keyword_groups"'];
    $steps = puzzleOf($this->id, Game::StepByStep)->solution;
    $final = puzzleOf($this->id, Game::Associations)->solution['final'];

    $running = $this->getJson("/api/games/{$this->id}")->assertOk();
    foreach ($forbidden as $needle) {
        expect($running->getContent())->not->toContain($needle);
    }
    $game = $running->json();
    expect(rtRound($game, 'connections')['view']['solution'])->toBeNull()
        ->and(rtRound($game, 'steps')['view']['answer'])->toBeNull()
        ->and(rtRound($game, 'associations')['view']['final']['connection'])->toBeNull()
        ->and($running->getContent())->not->toContain(json_encode($steps['answer']['text']))
        ->and($running->getContent())->not->toContain(json_encode($final['text']));

    $this->travel(63)->seconds();
    $closed = $this->getJson("/api/games/{$this->id}")->assertOk();
    foreach ($forbidden as $needle) {
        expect($closed->getContent())->not->toContain($needle);
    }
});

it('finishes a match on its own when every round is closed', function () {
    play($this->id, 'longest-word/stop')->assertOk();
    play($this->id, 'longest-word/submit', ['word' => null])->assertOk();
    foreach (['connections', 'quickfire', 'steps', 'associations'] as $key) {
        play($this->id, "{$key}/start")->assertOk();
    }
    $points = rtScore($this->id, 'quickfire');
    expect(rtRead($this->id)['status'])->toBe('in_progress');

    $this->travel(63)->seconds();
    $game = rtRead($this->id);

    expect($game['status'])->toBe('finished')
        ->and($game['total'])->toBe($points)
        ->and($game['finished_at'])->not->toBeNull();
});

it('closes a single play at 60 seconds with the same result as in a match', function (string $key) {
    $single = startSingle($key);
    $id = $single['id'];
    play($id, "{$key}/start")->assertOk();
    $points = rtScore($id, $key);

    $this->travel(63)->seconds();
    $game = rtRead($id);

    expect(rtRound($game, $key)['completed'])->toBeTrue()
        ->and(rtRound($game, $key)['score'])->toBe($points)
        ->and(rtRound($game, $key)['view']['timed_out'])->toBeTrue()
        ->and($game['mode'])->toBe('single')
        ->and($game['status'])->toBe('finished')
        ->and($game['total'])->toBe($points);
})->with('round timer games');

it('takes the grace seconds from the config', function () {
    config(['game.quickfire.grace_seconds' => 5]);
    play($this->id, 'quickfire/start')->assertOk();
    $this->travel(64)->seconds();

    play($this->id, 'quickfire/answer', ['index' => 0, 'option' => 0])->assertOk();

    $other = startGame();
    play($other['id'], 'quickfire/start')->assertOk();
    $this->travel(65)->seconds();

    play($other['id'], 'quickfire/answer', ['index' => 0, 'option' => 0])->assertConflict();
});

it('refuses start on another players play and without a session', function (string $key) {
    $this->actingAs(User::factory()->create());
    play($this->id, "{$key}/start")->assertForbidden();
    expect(PlayRound::query()->where('play_id', $this->id)->get()->every(fn (PlayRound $r) => ($r->state['play_ends_at'] ?? null) === null))->toBeTrue();

    app('auth')->forgetGuards();
    $this->postJson("/api/games/{$this->id}/{$key}/start")->assertUnauthorized();
})->with('round timer games');

it('closes the timed out round of another game when a move is made on a different round', function () {
    play($this->id, 'connections/start')->assertOk();
    $points = rtScore($this->id, 'connections');
    $this->travel(63)->seconds();

    $game = play($this->id, 'quickfire/answer', ['index' => 0, 'option' => 0])->assertOk()->json();

    $round = rtRound($game, 'connections');
    expect($round['completed'])->toBeTrue()
        ->and($round['view']['timed_out'])->toBeTrue()
        ->and($round['view']['solution'])->not->toBeNull()
        ->and($round['score'])->toBe($points)
        ->and(playRoundOf($this->id, Game::Connections)->finished_at)->not->toBeNull();
});

it('closes the timed out rounds before a finish and counts their points', function () {
    play($this->id, 'connections/start')->assertOk();
    $points = rtScore($this->id, 'connections');
    $this->travel(63)->seconds();

    $game = play($this->id, 'finish')->assertOk()->json();

    $round = rtRound($game, 'connections');
    expect($round['completed'])->toBeTrue()
        ->and($round['view']['timed_out'])->toBeTrue()
        ->and($round['view']['solution'])->not->toBeNull()
        ->and($game['status'])->toBe('finished')
        ->and($game['total'])->toBe($points)
        ->and(playRoundOf($this->id, Game::Connections)->finished_at)->not->toBeNull();
});
