<?php

use App\Enums\Game;
use App\Enums\RoundSetKind;
use App\Game\Rounds\Rounds;
use App\Models\ContentReport;
use App\Models\Play;
use App\Models\User;
use App\Puzzles\ConnectionsSchema;

/** The five round keys with the Game each plays and its maximum. */
function singleGames(): array
{
    return [
        'longest_word' => ['longest_word', Game::LongestWord, 24],
        'connections' => ['connections', Game::Connections, 16],
        'quickfire' => ['quickfire', Game::Quickfire, 100],
        'steps' => ['steps', Game::StepByStep, 20],
        'associations' => ['associations', Game::Associations, 30],
    ];
}

/**
 * Plays one round of a play to its end with the same fixed answers every time: Longest Word STRIKER on a known
 * board, every Connections pair, every Quickfire question right, Steps right on the first clue, the Associations
 * final right at once. Returns the last game JSON.
 */
function singlePlayRight(int $playId, Game $game): array
{
    switch ($game) {
        case Game::LongestWord:
            $round = playRoundOf($playId, Game::LongestWord)->round;
            $round->payload = ['letters' => mb_str_split('STRIKERBOAXZ')];
            $round->save();
            play($playId, 'longest-word/stop')->assertOk();

            return play($playId, 'longest-word/submit', ['word' => 'STRIKER'])->assertOk()->json();
        case Game::Connections:
            $tokens = array_values(playRoundOf($playId, Game::Connections)->round->secret['tokens']);
            foreach (range(0, ConnectionsSchema::PAIRS - 1) as $i) {
                $json = play($playId, 'connections/match', ['left_id' => $i, 'right_id' => $tokens[$i]])->assertOk()->json();
            }

            return $json;
        case Game::Quickfire:
            foreach (puzzlesOf($playId, Game::Quickfire) as $i => $puzzle) {
                $json = play($playId, 'quickfire/answer', ['index' => $i, 'option' => $puzzle->solution['answer_index']])->assertOk()->json();
            }

            return $json;
        case Game::StepByStep:
            return play($playId, 'steps/guess', ['guess' => puzzleOf($playId, Game::StepByStep)->solution['answer']['text']])->assertOk()->json();
        case Game::Associations:
            return play($playId, 'associations/guess', ['target' => 'F', 'guess' => puzzleOf($playId, Game::Associations)->solution['final']['text']])->assertOk()->json();
    }
}

/** A finished single play of the given game for the user, with the Quickfire score 10 * $right (Steps: 20 or 0). */
function finishSingle(User $user, string $key, int $right = 0): int
{
    $game = startSingle($key, $user);
    if ($key === 'quickfire') {
        foreach (array_slice(puzzlesOf($game['id'], Game::Quickfire), 0, $right) as $i => $puzzle) {
            play($game['id'], 'quickfire/answer', ['index' => $i, 'option' => $puzzle->solution['answer_index']])->assertOk();
        }
    }
    if ($key === 'steps' && $right > 0) {
        play($game['id'], 'steps/guess', ['guess' => puzzleOf($game['id'], Game::StepByStep)->solution['answer']['text']])->assertOk();
    }
    play($game['id'], 'finish')->assertOk();

    return $game['id'];
}

/** Checks that the game JSON holds no answer of its one round before that round is revealed. */
function expectNoSingleAnswers(array $game, Game $type): void
{
    $id = $game['id'];
    $json = json_encode($game, JSON_UNESCAPED_UNICODE);
    $round = array_values($game['rounds'])[0];

    expect($json)->not->toContain('answer_index')
        ->and($json)->not->toContain('"solution":{')
        ->and($json)->not->toContain('"secret"')
        ->and($json)->not->toContain('seed_word')
        ->and($json)->not->toContain('best_word');

    switch ($type) {
        case Game::StepByStep:
            $steps = puzzleOf($id, Game::StepByStep);
            expect(mb_strtolower($json))->not->toContain(mb_strtolower($steps->solution['answer']['text']));
            foreach (aliasesOf($steps->solution['answer']['entity_id']) as $alias) {
                expect(mb_strtolower($json))->not->toContain('"'.$alias.'"');
            }
            expect($round['view']['clues'])->toBe([$steps->content['steps'][0]])->and($round['view']['answer'])->toBeNull();
            break;
        case Game::Associations:
            $assoc = puzzleOf($id, Game::Associations);
            expect($json)->not->toContain($assoc->solution['final']['text']);
            foreach ($assoc->solution['columns'] as $column) {
                expect($json)->not->toContain($column['answer']['text']);
            }
            foreach ($round['view']['columns'] as $column) {
                expect($column['solution'])->toBeNull()->and($column['clues'])->toBeNull();
            }
            break;
        case Game::Quickfire:
            expect($round['view'])->not->toHaveKey('correct')->and($round['view']['answers'])->toBe([]);
            break;
        case Game::Connections:
            expect($round['view']['solution'])->toBeNull();
            foreach ($round['view']['right'] as $right) {
                expect($right['id'])->toBeString()->toHaveLength(12)->and($right['linked'])->toBeNull();
            }
            break;
        case Game::LongestWord:
            $secret = playRoundOf($id, Game::LongestWord)->round->secret;
            expect($round['view']['bag'])->toBeNull()
                ->and($round['view']['computer_word'])->toBeNull()
                ->and($json)->not->toContain('"'.$secret['seed_word'].'"')
                ->and($json)->not->toContain('"'.$secret['best_word'].'"');
            break;
    }
}

function expectNoSecretKeys(string $json): void
{
    foreach (['solution', 'secret', 'answer_index', 'best_word', 'seed_word'] as $key) {
        expect($json)->not->toContain($key);
    }
}

beforeEach(function () {
    seedContent();
});

it('starts a single Quickfire play with one round', function () {
    $game = startSingle('quickfire');

    expect($game['mode'])->toBe('single')
        ->and($game['status'])->toBe('in_progress')
        ->and($game['total'])->toBe(0)
        ->and($game['max'])->toBe(100)
        ->and($game['finished_at'])->toBeNull()
        ->and(array_keys($game['rounds']))->toBe(['quickfire'])
        ->and($game['rounds']['quickfire']['max'])->toBe(100)
        ->and($game['rounds']['quickfire']['completed'])->toBeFalse();

    $play = Play::query()->with('roundSet.rounds.roundPuzzles', 'playRounds')->findOrFail($game['id']);
    expect($play->user_id)->toBe(auth()->id())
        ->and($play->roundSet->kind)->toBe(RoundSetKind::Single)
        ->and($play->roundSet->rounds)->toHaveCount(1)
        ->and($play->roundSet->rounds[0]->game)->toBe(Game::Quickfire)
        ->and($play->roundSet->rounds[0]->position)->toBe(1)
        ->and($play->roundSet->rounds[0]->roundPuzzles)->toHaveCount(10)
        ->and($play->playRounds)->toHaveCount(1)
        ->and($play->playRounds[0]->round_id)->toBe($play->roundSet->rounds[0]->id);
});

it('starts a single play of every game with that game\'s maximum', function (string $key, Game $type, int $max) {
    $game = startSingle($key);

    expect($game['mode'])->toBe('single')
        ->and(array_keys($game['rounds']))->toBe([$key])
        ->and($game['max'])->toBe($max)
        ->and($game['max'])->toBe(Rounds::forKey($key)?->max())
        ->and(Play::query()->findOrFail($game['id'])->roundSet->rounds()->pluck('game')->all())->toBe([$type]);
})->with(singleGames());

it('marks a five-game match with mode match', function () {
    $game = startGame();

    expect($game['mode'])->toBe('match')->and($game['max'])->toBe(190);
    $this->getJson('/api/games/current')->assertOk()->assertJsonPath('mode', 'match');
});

it('refuses an unknown or missing game with 422', function (array $body) {
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/single-games', $body)->assertUnprocessable()->assertJsonValidationErrors('game');
    expect(Play::query()->count())->toBe(0);
})->with([
    'unknown' => [['game' => 'nope']],
    'the enum value, not the key' => [['game' => 'step_by_step']],
    'missing' => [[]],
    'not a string' => [['game' => ['quickfire']]],
]);

it('answers 404 to an unknown game key on every read', function (string $uri) {
    $this->actingAs(User::factory()->create());

    $this->getJson($uri)->assertNotFound();
})->with([
    '/api/single-games/nope',
    '/api/single-games/nope/current',
    '/api/single-games/nope/leaderboard',
    '/api/single-games/step_by_step',
]);

it('answers 401 to guests on every single-game route', function (string $method, string $uri) {
    $this->json($method, $uri, ['game' => 'quickfire'])->assertUnauthorized();
})->with([
    ['POST', '/api/single-games'],
    ['GET', '/api/single-games/quickfire'],
    ['GET', '/api/single-games/quickfire/current'],
    ['GET', '/api/single-games/quickfire/leaderboard'],
]);

it('scores a single play the same as that game\'s round in a match', function (string $key, Game $type, int $max) {
    $user = User::factory()->create();
    $match = startGame($user);
    $matchRound = singlePlayRight($match['id'], $type)['rounds'][$key];

    $single = startSingle($key, $user);
    $after = singlePlayRight($single['id'], $type);

    expect($matchRound['score'])->toBeGreaterThan(0)
        ->and($after['total'])->toBe($matchRound['score'])
        ->and($after['rounds'][$key]['score'])->toBe($matchRound['score'])
        ->and($after['max'])->toBe($matchRound['max'])
        ->and($after['max'])->toBe($max)
        ->and($after['status'])->toBe('finished')
        ->and(Play::query()->findOrFail($single['id'])->total_score)->toBe($matchRound['score']);
})->with(singleGames());

it('finishes on its own when its round is done and refuses moves afterwards', function () {
    $game = startSingle('quickfire');
    $id = $game['id'];

    foreach (range(0, 8) as $i) {
        play($id, 'quickfire/answer', ['index' => $i, 'option' => null])->assertOk()->assertJsonPath('status', 'in_progress');
    }
    $done = play($id, 'quickfire/answer', ['index' => 9, 'option' => null])->assertOk()->json();

    expect($done['status'])->toBe('finished')->and($done['finished_at'])->not->toBeNull()->and($done['mode'])->toBe('single');
    expect(Play::query()->findOrFail($id)->finished_at)->not->toBeNull();
    $this->getJson("/api/games/{$id}")->assertOk()->assertJsonPath('status', 'finished')->assertJsonPath('mode', 'single');
    play($id, 'quickfire/answer', ['index' => 0, 'option' => 0])
        ->assertConflict()->assertJsonPath('message', 'This game is finished. Start a new one.');
    play($id, 'finish')->assertOk()->assertJsonPath('status', 'finished');
    $this->getJson('/api/single-games/quickfire/current')->assertNotFound()->assertJsonPath('message', 'No game in progress.');
});

it('finishes on request', function () {
    $game = startSingle('steps');

    $done = play($game['id'], 'finish')->assertOk()->json();
    expect($done['status'])->toBe('finished')->and($done['total'])->toBe(0)->and($done['max'])->toBe(20);
    play($game['id'], 'steps/next')->assertConflict();
});

it('keeps a match and a single play apart', function () {
    $user = User::factory()->create();
    $match = startGame($user);
    $single = startSingle('quickfire', $user);

    expect(Play::query()->findOrFail($match['id'])->finished_at)->toBeNull();
    $this->getJson('/api/games/current')->assertOk()->assertJsonPath('id', $match['id'])->assertJsonPath('mode', 'match');
    $this->getJson('/api/single-games/quickfire/current')->assertOk()->assertJsonPath('id', $single['id'])->assertJsonPath('mode', 'single');

    $newMatch = startGame($user);
    expect(Play::query()->findOrFail($match['id'])->finished_at)->not->toBeNull()
        ->and(Play::query()->findOrFail($single['id'])->finished_at)->toBeNull();
    $this->getJson('/api/games/current')->assertOk()->assertJsonPath('id', $newMatch['id']);
    $this->getJson('/api/single-games/quickfire/current')->assertOk()->assertJsonPath('id', $single['id']);
});

it('answers 404 on current without a single play of that game, also with a match in progress', function () {
    $user = User::factory()->create();
    startGame($user);
    startSingle('steps', $user);

    $this->getJson('/api/single-games/quickfire/current')->assertNotFound()->assertJsonPath('message', 'No game in progress.');
});

it('finishes the single play of the same game only, with its score', function () {
    $user = User::factory()->create();
    $first = startSingle('quickfire', $user);
    $right = (int) puzzlesOf($first['id'], Game::Quickfire)[0]->solution['answer_index'];
    play($first['id'], 'quickfire/answer', ['index' => 0, 'option' => $right])->assertOk();
    $steps = startSingle('steps', $user);
    $match = startGame($user);

    expect(Play::query()->findOrFail($first['id'])->finished_at)->toBeNull();

    $second = startSingle('quickfire', $user);
    $old = Play::query()->findOrFail($first['id']);
    expect($old->finished_at)->not->toBeNull()
        ->and($old->total_score)->toBe(10)
        ->and(Play::query()->findOrFail($steps['id'])->finished_at)->toBeNull()
        ->and(Play::query()->findOrFail($match['id'])->finished_at)->toBeNull()
        ->and($user->plays()->whereNull('finished_at')->orderBy('id')->pluck('id')->all())->toBe([$steps['id'], $match['id'], $second['id']]);
    $this->getJson('/api/single-games/quickfire/current')->assertOk()->assertJsonPath('id', $second['id']);
});

it('keeps single plays out of the leaderboard, my games and my stats', function () {
    $user = User::factory()->create(['name' => 'Solo']);
    finishSingle($user, 'quickfire', 3);
    startSingle('steps', $user);

    $this->getJson('/api/leaderboard')->assertOk()->assertExactJson(['data' => []]);
    $this->getJson('/api/me/games')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('data', []);
    $this->getJson('/api/me/stats')->assertOk()->assertJsonPath('played', 0)->assertJsonPath('best', null)->assertJsonPath('average', null);

    $match = startGame($user);
    play($match['id'], 'finish')->assertOk();

    expect(array_column($this->getJson('/api/leaderboard')->json('data'), 'game_id'))->toBe([$match['id']])
        ->and(array_column($this->getJson('/api/me/games')->json('data'), 'id'))->toBe([$match['id']]);
    $this->getJson('/api/me/stats')->assertOk()->assertJsonPath('played', 1)->assertJsonPath('best', 0)->assertJsonPath('average', 0.0);
});

it('returns no best and no average without finished single plays', function () {
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 5);
    startSingle('quickfire', $user);

    $this->getJson('/api/single-games/quickfire')->assertOk()->assertExactJson([
        'game' => 'quickfire',
        'max' => 100,
        'played' => 0,
        'best' => null,
        'average' => null,
        'in_progress' => true,
        'history' => [],
    ]);
});

it('returns the caller\'s best, average and history of one game', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    finishSingle($other, 'quickfire', 10);
    finishSingle($user, 'steps', 1);
    finishGameWithRightAnswers($user, 10);
    $a = finishSingle($user, 'quickfire', 1);
    $this->travel(1)->minutes();
    $b = finishSingle($user, 'quickfire', 3);
    $this->travel(1)->minutes();
    $c = finishSingle($user, 'quickfire', 0);

    $this->actingAs($user);
    $stats = $this->getJson('/api/single-games/quickfire')->assertOk()->json();

    expect(array_keys($stats))->toBe(['game', 'max', 'played', 'best', 'average', 'in_progress', 'history'])
        ->and($stats['game'])->toBe('quickfire')
        ->and($stats['max'])->toBe(100)
        ->and($stats['played'])->toBe(3)
        ->and($stats['best'])->toBe(30)
        ->and($stats['average'])->toBe(13.3)
        ->and($stats['in_progress'])->toBeFalse()
        ->and(array_column($stats['history'], 'id'))->toBe([$c, $b, $a])
        ->and(array_column($stats['history'], 'score'))->toBe([0, 30, 10])
        ->and(array_column($stats['history'], 'max'))->toBe([100, 100, 100]);
    foreach ($stats['history'] as $row) {
        expect(array_keys($row))->toBe(['id', 'score', 'max', 'finished_at'])
            ->and($row['finished_at'])->toBeString();
    }
    expectNoSecretKeys(json_encode($stats));

    $this->getJson('/api/single-games/steps')->assertOk()
        ->assertJsonPath('played', 1)->assertJsonPath('best', 20)->assertJsonPath('average', 20.0)->assertJsonPath('max', 20);

    startSingle('quickfire', $user);
    $this->getJson('/api/single-games/quickfire')->assertOk()->assertJsonPath('in_progress', true)->assertJsonPath('played', 3);
});

it('keeps a whole number average a float', function () {
    $user = User::factory()->create();
    finishSingle($user, 'quickfire', 2);

    $stats = $this->getJson('/api/single-games/quickfire')->assertOk();
    expect($stats->getContent())->toContain('"average":20.0');
});

it('lists the newest 20 finished single plays of a game in the history', function () {
    $user = User::factory()->create();
    $ids = [];
    foreach (range(1, 21) as $_) {
        $ids[] = finishSingle($user, 'steps');
        $this->travel(1)->seconds();
    }

    $stats = $this->getJson('/api/single-games/steps')->assertOk()->json();
    expect($stats['played'])->toBe(21)
        ->and(array_column($stats['history'], 'id'))->toBe(array_slice(array_reverse($ids), 0, 20));
});

it('ranks the finished single plays of one game', function () {
    $alice = User::factory()->create(['name' => 'Alice']);
    $bob = User::factory()->create(['name' => 'Bob']);
    $a = finishSingle($alice, 'quickfire', 2);
    $this->travel(1)->minutes();
    $b = finishSingle($bob, 'quickfire', 5);
    $this->travel(1)->minutes();
    $a2 = finishSingle($alice, 'quickfire', 2);
    finishSingle($bob, 'steps', 1);
    finishGameWithRightAnswers($bob, 10);
    startSingle('quickfire', $bob);

    $this->actingAs($alice);
    $board = $this->getJson('/api/single-games/quickfire/leaderboard')->assertOk()->json();

    expect(array_keys($board))->toBe(['data'])
        ->and(array_column($board['data'], 'game_id'))->toBe([$b, $a, $a2])
        ->and(array_column($board['data'], 'name'))->toBe(['Bob', 'Alice', 'Alice'])
        ->and(array_column($board['data'], 'score'))->toBe([50, 20, 20])
        ->and(array_column($board['data'], 'rank'))->toBe([1, 2, 3])
        ->and(array_column($board['data'], 'is_me'))->toBe([false, true, true]);
    foreach ($board['data'] as $row) {
        expect(array_keys($row))->toBe(['rank', 'game_id', 'name', 'score', 'max', 'finished_at', 'is_me'])
            ->and($row['max'])->toBe(Rounds::forKey('quickfire')?->max())
            ->and($row['finished_at'])->toBeString();
    }
    expectNoSecretKeys(json_encode($board));

    $steps = $this->getJson('/api/single-games/steps/leaderboard')->assertOk()->json('data');
    expect(array_column($steps, 'name'))->toBe(['Bob'])->and($steps[0]['max'])->toBe(20)->and($steps[0]['score'])->toBe(20);
    $this->getJson('/api/single-games/connections/leaderboard')->assertOk()->assertExactJson(['data' => []]);
});

it('lists at most 20 rows on a game leaderboard', function () {
    $user = User::factory()->create();
    foreach (range(1, 21) as $_) {
        finishSingle($user, 'steps');
    }

    expect($this->getJson('/api/single-games/steps/leaderboard')->assertOk()->json('data'))->toHaveCount(20);
});

it('keeps a single play to its owner', function () {
    $game = startSingle('steps');
    $this->actingAs(User::factory()->create());

    $this->getJson("/api/games/{$game['id']}")->assertForbidden();
    play($game['id'], 'steps/next')->assertForbidden();
    play($game['id'], 'finish')->assertForbidden();
    play($game['id'], 'report', ['round' => 'steps', 'target' => 'round', 'note' => 'x'])->assertNotFound();
    $this->getJson('/api/single-games/steps/current')->assertNotFound();
    $this->getJson('/api/single-games/steps')->assertOk()->assertJsonPath('in_progress', false);
    expect(ContentReport::query()->count())->toBe(0);
});

it('answers 404 to an action of a game the single play does not have', function (string $path, array $data) {
    $game = startSingle('steps');

    play($game['id'], $path, $data)->assertNotFound();
    expect(Play::query()->findOrFail($game['id'])->finished_at)->toBeNull();
    play($game['id'], 'steps/next')->assertOk();
})->with([
    ['quickfire/answer', ['index' => 0, 'option' => 0]],
    ['connections/finish', []],
    ['longest-word/stop', []],
    ['associations/open', ['field' => 'A1']],
]);

it('answers 404 to a report on a game the single play does not have', function (string $round, string $target) {
    $game = startSingle('steps');

    play($game['id'], 'report', ['round' => $round, 'target' => $target, 'note' => 'Wrong.'])->assertNotFound();
    expect(ContentReport::query()->count())->toBe(0);
    play($game['id'], 'report', ['round' => 'steps', 'target' => 'round', 'note' => 'Wrong.'])->assertNoContent();
})->with([
    ['quickfire', 'q:1'],
    ['connections', 'round'],
    ['longest_word', 'word:-'],
    ['longest_word', 'word:STRIKER'],
]);

it('never sends an answer of an unrevealed round of a single play', function (string $key, Game $type) {
    $game = startSingle($key);
    expectNoSingleAnswers($game, $type);

    $current = $this->getJson("/api/single-games/{$key}/current")->assertOk()->json();
    expect($current['id'])->toBe($game['id']);
    expectNoSingleAnswers($current, $type);

    expectNoSecretKeys($this->getJson("/api/single-games/{$key}")->assertOk()->getContent());
    expectNoSecretKeys($this->getJson("/api/single-games/{$key}/leaderboard")->assertOk()->getContent());
})->with(singleGames());
