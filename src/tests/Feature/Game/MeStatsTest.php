<?php

use App\Enums\Game;
use App\Enums\RoundSetKind;
use App\Game\Rounds\Rounds;
use App\Models\Play;
use App\Models\RoundSet;
use App\Models\User;
use Illuminate\Support\Arr;

/** Finishes a new match for the user with the first Quickfire questions answered right, then wrong, then skipped. */
function finishGameWith(User $user, int $right, int $wrong = 0, int $skipped = 0): int
{
    $game = startGame($user);
    answerQuickfire($game['id'], $right, $wrong, $skipped);
    play($game['id'], 'finish')->assertOk();

    return $game['id'];
}

/** Answers the play's Quickfire questions in order: right ones, then wrong ones, then skips. */
function answerQuickfire(int $playId, int $right, int $wrong = 0, int $skipped = 0): void
{
    $puzzles = puzzlesOf($playId, Game::Quickfire);
    for ($i = 0; $i < $right + $wrong + $skipped; $i++) {
        $answer = $puzzles[$i]->solution['answer_index'];
        $option = match (true) {
            $i < $right => $answer,
            $i < $right + $wrong => ($answer + 1) % 4,
            default => null,
        };
        play($playId, 'quickfire/answer', ['index' => $i, 'option' => $option])->assertOk();
    }
}

/** A finished match stored directly, with the given total and no rounds. */
function storedMatch(User $user, int $total): void
{
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Solo]);
    Play::query()->create(['user_id' => $user->id, 'round_set_id' => $set->id, 'started_at' => now(), 'total_score' => $total, 'finished_at' => now()]);
}

/** The whole answer of a player without a finished play. */
function emptyStats(): array
{
    $none = ['played' => 0, 'guesses' => 0, 'accepted' => 0, 'accuracy' => null];
    $buckets = [
        [-10, -1], [0, 9], [10, 19], [20, 29], [30, 39], [40, 49], [50, 59], [60, 69], [70, 79], [80, 89], [90, 99],
        [100, 109], [110, 119], [120, 120],
    ];

    return [
        'played' => 0,
        'best' => null,
        'average' => null,
        'per_game' => ['longest_word' => $none, 'connections' => $none, 'quickfire' => $none, 'steps' => $none, 'associations' => $none],
        'histogram' => array_map(fn (array $b) => ['from' => $b[0], 'to' => $b[1], 'count' => 0], $buckets),
        'percentile' => null,
        'points' => 0,
        'versus' => ['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'win_rate' => null, 'points' => 0],
        'games' => array_map(
            fn (int $max) => ['plays' => 0, 'best' => null, 'average' => null, 'max' => $max],
            ['longest_word' => 24, 'connections' => 16, 'quickfire' => 30, 'steps' => 20, 'associations' => 30],
        ),
        'form' => [],
    ];
}

/** The three match values of an answer. */
function basics(array $json): array
{
    return Arr::only($json, ['played', 'best', 'average']);
}

/** The stats of the given player, or of the one acting. */
function myStats(?User $user = null): array
{
    if ($user !== null) {
        test()->actingAs($user);
    }

    return test()->getJson('/api/me/stats')->assertOk()->json();
}

it('returns no best and no average without finished games', function () {
    seedContent();
    $this->actingAs(User::factory()->create());

    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(emptyStats());
});

it('counts the finished solo games of the caller', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);
    finishGameWithRightAnswers($user, 10);

    $stats = $this->getJson('/api/me/stats')->assertOk()->json();

    expect(basics($stats))->toBe(['played' => 2, 'best' => 30, 'average' => 16.5])
        ->and($stats['average'])->toBeFloat();
});

it('leaves out a game in progress', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);
    $open = startGame($user);
    play($open['id'], 'quickfire/answer', ['index' => 0, 'option' => puzzlesOf($open['id'], Game::Quickfire)[0]->solution['answer_index']])->assertOk();

    expect(basics(myStats()))->toBe(['played' => 1, 'best' => 3, 'average' => 3.0]);
});

it('leaves out the games of other players', function () {
    seedContent();
    finishGameWithRightAnswers(User::factory()->create(), 10);
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);

    $this->actingAs($user);
    expect(basics(myStats()))->toBe(['played' => 1, 'best' => 3, 'average' => 3.0]);

    $this->actingAs(User::factory()->create());
    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(emptyStats());
});

it('leaves out a finished duel play', function () {
    seedContent();
    $user = User::factory()->create();
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);
    Play::query()->create(['user_id' => $user->id, 'round_set_id' => $set->id, 'started_at' => now(), 'total_score' => 150, 'finished_at' => now()]);
    $this->actingAs($user);

    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(emptyStats());

    finishGameWithRightAnswers($user, 1);
    expect(basics(myStats()))->toBe(['played' => 1, 'best' => 3, 'average' => 3.0]);
});

it('rounds the average to one decimal', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);
    finishGameWithRightAnswers($user, 1);
    finishGameWithRightAnswers($user, 2);

    expect(basics(myStats()))->toBe(['played' => 3, 'best' => 6, 'average' => 4.0]);
});

it('leaves out the finished play of a running battle', function () {
    seedContent();
    $a = User::factory()->create();
    $b = User::factory()->create();
    $duel = startDuel($a, $b);
    duelScore($duel, $a, 3);
    duelFinish($duel, $a);

    $this->actingAs($a);
    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(emptyStats());
    expect($this->getJson('/api/me/games')->assertOk()->json('data'))->toBe([]);
});

it('answers the match values first, then the later keys in the order they were added, with the games in play order', function () {
    seedContent();
    $this->actingAs(User::factory()->create());

    $stats = myStats();

    expect(array_keys($stats))->toBe(['played', 'best', 'average', 'per_game', 'histogram', 'percentile', 'points', 'versus', 'games', 'form'])
        ->and(array_keys($stats['versus']))->toBe(['played', 'won', 'drawn', 'lost', 'win_rate', 'points'])
        ->and(array_keys($stats['games']))->toBe(['longest_word', 'connections', 'quickfire', 'steps', 'associations'])
        ->and(array_keys($stats['games']['quickfire']))->toBe(['plays', 'best', 'average', 'max'])
        ->and(array_keys($stats['per_game']))->toBe(['longest_word', 'connections', 'quickfire', 'steps', 'associations'])
        ->and(array_keys($stats['per_game']['quickfire']))->toBe(['played', 'guesses', 'accepted', 'accuracy'])
        ->and(array_keys($stats['histogram'][0]))->toBe(['from', 'to', 'count']);
});

it('counts finished matches and finished single plays per game, and matches only elsewhere', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWith($user, 2, 1);
    $single = startSingle('quickfire', $user);
    answerQuickfire($single['id'], 1);
    play($single['id'], 'finish')->assertOk();

    $stats = myStats();

    expect($stats['per_game']['quickfire'])->toBe(['played' => 2, 'guesses' => 4, 'accepted' => 3, 'accuracy' => 75.0]);
    foreach (['longest_word', 'connections', 'steps', 'associations'] as $key) {
        expect($stats['per_game'][$key])->toBe(['played' => 1, 'guesses' => 0, 'accepted' => 0, 'accuracy' => null]);
    }
    expect(basics($stats))->toBe(['played' => 1, 'best' => 5, 'average' => 5.0])
        ->and($stats['histogram'][1])->toBe(['from' => 0, 'to' => 9, 'count' => 1])
        ->and(array_sum(array_column($stats['histogram'], 'count')))->toBe(1);
});

it('counts a Quickfire skip as a wrong answer', function () {
    seedContent();
    finishGameWith(User::factory()->create(), 1, 0, 1);

    $quickfire = myStats()['per_game']['quickfire'];

    expect($quickfire)->toBe(['played' => 1, 'guesses' => 2, 'accepted' => 1, 'accuracy' => 50.0])
        ->and($quickfire['accuracy'])->toBeFloat();
});

it('rounds the accuracy to one decimal', function () {
    seedContent();
    finishGameWith(User::factory()->create(), 1, 2);

    expect(myStats()['per_game']['quickfire']['accuracy'])->toBe(33.3);
});

it('reports Step by Step under the steps key', function () {
    seedContent();
    $game = startGame();
    $answer = puzzleOf($game['id'], Game::StepByStep)->solution['answer']['text'];
    play($game['id'], 'steps/guess', ['guess' => 'Somebody Else'])->assertOk();
    play($game['id'], 'steps/next')->assertOk();
    play($game['id'], 'steps/guess', ['guess' => $answer])->assertOk();
    play($game['id'], 'finish')->assertOk();

    $perGame = myStats()['per_game'];

    expect($perGame['steps'])->toBe(['played' => 1, 'guesses' => 2, 'accepted' => 1, 'accuracy' => 50.0])
        ->and($perGame)->not->toHaveKey('step_by_step');
});

it('changes none of the new values for duel plays and plays in progress', function () {
    seedContent();
    storedMatch(User::factory()->create(), 0);
    $user = User::factory()->create();
    finishGameWith($user, 1, 1);
    $before = myStats();

    $match = startGame($user);
    answerQuickfire($match['id'], 10);
    $single = startSingle('quickfire', $user);
    answerQuickfire($single['id'], 2);
    $duel = startDuel($user, User::factory()->create());
    duelScore($duel, $user, 3);
    duelFinish($duel, $user);

    $after = myStats($user);

    expect($before['percentile'])->toBe(50)
        ->and($after['per_game'])->toBe($before['per_game'])
        ->and($after['histogram'])->toBe($before['histogram'])
        ->and($after['percentile'])->toBe($before['percentile']);
});

it('counts the match totals in buckets of 10, empty ones included', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWith($user, 1);
    finishGameWith($user, 10);
    finishGameWith($user, 0, 1);
    finishGameWith($user, 0);

    $histogram = myStats()['histogram'];
    // -1, 0, 3 and 30.
    $expected = emptyStats()['histogram'];
    foreach ([0 => 1, 1 => 2, 4 => 1] as $index => $count) {
        $expected[$index]['count'] = $count;
    }

    expect($histogram)->toHaveCount(14)->toBe($expected);
});

it('counts a stored total above the maximum in the last bucket', function () {
    $user = User::factory()->create();
    storedMatch($user, 190);

    $histogram = myStats($user)['histogram'];

    expect($histogram[13])->toBe(['from' => 120, 'to' => 120, 'count' => 1])
        ->and(array_sum(array_column($histogram, 'count')))->toBe(1);
});

it('counts totals at and beyond the bounds in the first and last bucket', function () {
    $user = User::factory()->create();
    storedMatch($user, -10);
    storedMatch($user, -11);
    storedMatch($user, 120);

    $histogram = myStats($user)['histogram'];

    expect($histogram[0])->toBe(['from' => -10, 'to' => -1, 'count' => 2])
        ->and($histogram[13])->toBe(['from' => 120, 'to' => 120, 'count' => 1])
        ->and(array_sum(array_column($histogram, 'count')))->toBe(3);
});

it('gives the share of players whose best match is below the caller\'s best', function () {
    [$a, $b, $c, $d, $e] = User::factory()->count(5)->create()->all();
    storedMatch($a, 100);
    storedMatch($b, 10);
    storedMatch($c, 10);
    storedMatch($c, 50);

    expect(myStats($c)['percentile'])->toBe(33)
        ->and(myStats($a)['percentile'])->toBe(67)
        ->and(myStats($b)['percentile'])->toBe(0)
        ->and(myStats($d)['percentile'])->toBeNull();

    // A tie is not below.
    storedMatch($e, 50);
    expect(myStats($c)['percentile'])->toBe(25);
});

it('leaves a deleted player out of the percentile', function () {
    [$user, $other, $gone] = User::factory()->count(3)->create()->all();
    storedMatch($user, 100);
    storedMatch($other, 10);
    expect(myStats($user)['percentile'])->toBe(50);

    storedMatch($gone, 90);
    expect(myStats($user)['percentile'])->toBe(67);

    $gone->delete();
    expect(Play::query()->where('user_id', $gone->id)->count())->toBe(1)
        ->and(myStats($user)['percentile'])->toBe(50);
});

it('gives no percentile without a finished match, whatever other players and single plays hold', function () {
    seedContent();
    storedMatch(User::factory()->create(), 100);
    $user = User::factory()->create();
    $single = startSingle('quickfire', $user);
    answerQuickfire($single['id'], 1);
    play($single['id'], 'finish')->assertOk();

    $stats = myStats();

    expect($stats['percentile'])->toBeNull()
        ->and(basics($stats))->toBe(['played' => 0, 'best' => null, 'average' => null])
        ->and($stats['histogram'])->toBe(emptyStats()['histogram'])
        ->and($stats['per_game']['quickfire'])->toBe(['played' => 1, 'guesses' => 1, 'accepted' => 1, 'accuracy' => 100.0]);
});

it('sums the points of the finished matches', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);
    finishGameWithRightAnswers($user, 10);
    $open = startGame($user);
    play($open['id'], 'quickfire/answer', ['index' => 0, 'option' => puzzlesOf($open['id'], Game::Quickfire)[0]->solution['answer_index']])->assertOk();

    expect(myStats()['points'])->toBe(33);
});

it('gives plays, best and average per game over finished matches', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);
    finishGameWithRightAnswers($user, 10);

    $games = myStats()['games'];

    expect($games['quickfire'])->toBe(['plays' => 2, 'best' => 30, 'average' => 16.5, 'max' => 30])
        ->and($games['quickfire']['average'])->toBeFloat()
        ->and($games['steps'])->toBe(['plays' => 2, 'best' => 0, 'average' => 0.0, 'max' => 20]);
    foreach ($games as $key => $game) {
        expect($game['max'])->toBe(Rounds::forKey($key)->max());
    }
});

it('counts no single play and no battle in points and games', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);
    $single = startSingle('quickfire', $user);
    answerQuickfire($single['id'], 5);
    play($single['id'], 'finish')->assertOk();
    $other = User::factory()->create();
    $duel = startDuel($user, $other);
    duelScore($duel, $user, 3);
    duelScore($duel, $other, 1);
    duelFinish($duel, $user);
    duelFinish($duel, $other);

    $stats = myStats($user);

    expect($stats['points'])->toBe(3)
        ->and($stats['games']['quickfire'])->toBe(['plays' => 1, 'best' => 3, 'average' => 3.0, 'max' => 30]);
});

it('counts a stored match without rounds in points only', function () {
    $user = User::factory()->create();
    storedMatch($user, 150);

    $stats = myStats($user);

    expect($stats['points'])->toBe(150)
        ->and(array_column($stats['games'], 'plays'))->toBe([0, 0, 0, 0, 0]);
});
