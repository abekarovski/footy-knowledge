<?php

use App\Accounts\AccountDeleter;
use App\Catalogue\EntityWriter;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleStatus;
use App\Enums\RoundSetKind;
use App\Models\Play;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('starts a game with five rounds', function () {
    seedContent();
    $game = startGame();

    expect($game['id'])->toBeInt()
        ->and($game['status'])->toBe('in_progress')
        ->and($game['total'])->toBe(0)
        ->and($game['max'])->toBe(190)
        ->and($game['finished_at'])->toBeNull()
        ->and($game['now'])->toBeInt()
        ->and(array_keys($game['rounds']))->toBe(['longest_word', 'connections', 'quickfire', 'steps', 'associations']);

    foreach ($game['rounds'] as $round) {
        expect($round['score'])->toBe(0)->and($round['completed'])->toBeFalse();
    }
    expect(array_column($game['rounds'], 'max'))->toBe([24, 16, 100, 20, 30]);
});

it('stores the game as a solo round set with one play and the puzzles it uses', function () {
    seedContent();
    $game = startGame();

    $play = Play::query()->with('roundSet.rounds.roundPuzzles.puzzle', 'playRounds')->findOrFail($game['id']);
    expect($play->user_id)->toBe(auth()->id())
        ->and($play->started_at)->not->toBeNull()
        ->and($play->finished_at)->toBeNull()
        ->and($play->roundSet->kind)->toBe(RoundSetKind::Solo)
        ->and($play->playRounds)->toHaveCount(5);

    $rounds = $play->roundSet->rounds;
    expect($rounds->pluck('game')->all())->toBe([Game::LongestWord, Game::Connections, Game::Quickfire, Game::StepByStep, Game::Associations])
        ->and($rounds->pluck('position')->all())->toBe([1, 2, 3, 4, 5])
        ->and($rounds->map(fn ($r) => $r->roundPuzzles->count())->all())->toBe([0, 1, 10, 1, 1]);

    foreach ($rounds as $round) {
        foreach ($round->roundPuzzles as $rp) {
            expect($rp->puzzle->game)->toBe($round->game)->and($rp->puzzle->status)->toBe(PuzzleStatus::Published);
        }
    }
    expect($rounds[2]->roundPuzzles->pluck('position')->all())->toBe(range(1, 10))
        ->and($rounds[2]->roundPuzzles->pluck('puzzle_id')->unique())->toHaveCount(10);
});

it('uses published puzzles only', function () {
    seedContent();
    Puzzle::query()->where('game', Game::StepByStep)->where('label', 'Zinedine Zidane')->update(['status' => PuzzleStatus::Retired]);

    foreach (range(1, 6) as $_) {
        $game = startGame();
        expect(puzzleOf($game['id'], Game::StepByStep)->label)->toBe('Ajax');
    }
});

it('answers 503 when there is no content to play', function () {
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/games')->assertStatus(503)->assertJsonStructure(['message']);
    expect(Play::query()->count())->toBe(0)->and(RoundSet::query()->count())->toBe(0);
});

it('finishes the game in progress when a new one starts', function () {
    seedContent();
    $user = User::factory()->create();
    $first = startGame($user);
    $second = startGame($user);

    expect(Play::query()->find($first['id'])->finished_at)->not->toBeNull()
        ->and($user->plays()->whereNull('finished_at')->pluck('id')->all())->toBe([$second['id']]);
});

it('answers 401 and starts nothing when the account was deleted after the request signed in', function (string $uri, array $body) {
    seedContent();
    $user = User::factory()->create();
    $this->actingAs($user);
    startGame($user);
    // The guard keeps the model loaded before the delete: a request that passed auth before the delete committed.
    app(AccountDeleter::class)->delete($user);
    $plays = Play::query()->count();
    $sets = RoundSet::query()->count();

    $this->postJson($uri, $body)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

    expect(Play::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(Play::query()->count())->toBe($plays)
        ->and(RoundSet::query()->count())->toBe($sets);
})->with([
    'match' => ['/api/games', []],
    'single play' => ['/api/single-games', ['game' => 'quickfire']],
]);

it('returns the current game, or 404 without one', function () {
    seedContent();
    $this->actingAs(User::factory()->create());
    $this->getJson('/api/games/current')->assertNotFound()->assertJsonPath('message', 'No game in progress.');

    $game = startGame(auth()->user());
    $this->getJson('/api/games/current')->assertOk()->assertJsonPath('id', $game['id']);
    $this->getJson("/api/games/{$game['id']}")->assertOk()->assertJsonPath('id', $game['id']);
});

it('keeps a game to its owner', function () {
    seedContent();
    $game = startGame();
    $this->actingAs(User::factory()->create());

    $this->getJson("/api/games/{$game['id']}")->assertForbidden();
    $this->getJson('/api/games/current')->assertNotFound();
    play($game['id'], 'steps/next')->assertForbidden();
    play($game['id'], 'finish')->assertForbidden();
});

it('answers 404 to an unknown game', function () {
    seedContent();
    startGame();

    $this->getJson('/api/games/999999')->assertNotFound();
    play(999999, 'steps/next')->assertNotFound();
});

it('answers 401 to guests on every game route', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['POST', '/api/games'],
    ['GET', '/api/games/current'],
    ['GET', '/api/games/1'],
    ['POST', '/api/games/1/finish'],
    ['POST', '/api/games/1/longest-word/stop'],
    ['POST', '/api/games/1/connections/match'],
    ['POST', '/api/games/1/quickfire/answer'],
    ['POST', '/api/games/1/steps/guess'],
    ['POST', '/api/games/1/associations/open'],
    ['GET', '/api/leaderboard'],
    ['GET', '/api/me/games'],
    ['GET', '/api/me/stats'],
]);

it('finishes on request and refuses moves afterwards', function () {
    seedContent();
    $game = startGame();
    play($game['id'], 'steps/next')->assertOk();

    $done = play($game['id'], 'finish')->assertOk()->json();
    expect($done['status'])->toBe('finished')->and($done['finished_at'])->not->toBeNull();
    play($game['id'], 'steps/next')->assertConflict()->assertJsonPath('message', 'This game is finished. Start a new one.');
    $this->getJson('/api/games/current')->assertNotFound();
    $this->getJson("/api/games/{$game['id']}")->assertOk()->assertJsonPath('status', 'finished');
});

it('finishes on its own when all five rounds are done', function () {
    seedContent();
    $game = startGame();
    $id = $game['id'];

    play($id, 'longest-word/stop')->assertOk();
    play($id, 'longest-word/submit', ['word' => null])->assertOk();
    play($id, 'connections/finish')->assertOk();
    foreach (range(0, 9) as $i) {
        play($id, 'quickfire/answer', ['index' => $i, 'option' => null])->assertOk();
    }
    setState($id, Game::StepByStep, ['step' => 7]);
    play($id, 'steps/give-up')->assertOk()->assertJsonPath('status', 'in_progress');
    $done = play($id, 'associations/give-up')->assertOk()->json();

    expect($done['status'])->toBe('finished')->and($done['finished_at'])->not->toBeNull()->and($done['total'])->toBe(0);
    $play = Play::query()->with('playRounds')->findOrFail($id);
    expect($play->finished_at)->not->toBeNull()
        ->and($play->playRounds->every(fn ($r) => $r->finished_at !== null))->toBeTrue();
});

it('keeps the play total equal to the sum of its rounds', function () {
    seedContent();
    $game = startGame();
    $id = $game['id'];
    $right = (int) puzzlesOf($id, Game::Quickfire)[0]->solution['answer_index'];

    $after = play($id, 'quickfire/answer', ['index' => 0, 'option' => $right])->assertOk()->json();

    expect($after['total'])->toBe(10)
        ->and(Play::query()->findOrFail($id)->total_score)->toBe(10)
        ->and(playRoundOf($id, Game::Quickfire)->score)->toBe(10);
});

it('never sends an answer of an unrevealed round', function () {
    seedContent();
    $game = startGame();
    $id = $game['id'];
    $rounds = $game['rounds'];
    $outside = array_diff_key($game, ['rounds' => true]);

    // Answers can also be visible text of another round (Antoine Griezmann is an Associations column and a
    // Connections item), so each round's answers are checked against that round and the fields outside rounds.
    $steps = puzzleOf($id, Game::StepByStep);
    $json = mb_strtolower(json_encode([$outside, $rounds['steps']], JSON_UNESCAPED_UNICODE));
    expect($json)->not->toContain(mb_strtolower($steps->solution['answer']['text']));
    foreach (aliasesOf($steps->solution['answer']['entity_id']) as $alias) {
        expect($json)->not->toContain('"'.$alias.'"');
    }
    expect($rounds['steps']['view']['clues'])->toBe([$steps->content['steps'][0]])
        ->and($rounds['steps']['view']['answer'])->toBeNull();

    $assoc = puzzleOf($id, Game::Associations);
    $json = json_encode([$outside, $rounds['associations']], JSON_UNESCAPED_UNICODE);
    expect($json)->not->toContain($assoc->solution['final']['text']);
    foreach ($assoc->solution['columns'] as $column) {
        expect($json)->not->toContain($column['answer']['text']);
    }
    expect($rounds['associations']['view']['fields'])->toBe([]);
    foreach ($rounds['associations']['view']['columns'] as $column) {
        expect($column['solution'])->toBeNull()->and($column['clues'])->toBeNull();
    }

    expect($rounds['quickfire']['view'])->not->toHaveKey('correct')
        ->and($rounds['quickfire']['view']['answers'])->toBe([])
        ->and(json_encode($game))->not->toContain('answer_index')
        ->and(json_encode($game))->not->toContain('"solution":{');

    expect($rounds['connections']['view']['solution'])->toBeNull();
    foreach ($rounds['connections']['view']['right'] as $right) {
        expect($right['id'])->toBeString()->toHaveLength(12)->and($right['linked'])->toBeNull();
    }

    expect($rounds['longest_word']['view']['bag'])->toBeNull()
        ->and($rounds['longest_word']['view']['computer_word'])->toBeNull()
        ->and(json_encode($game))->not->toContain('seed_word')
        ->and(json_encode($game))->not->toContain('best_word');
});

it('never sends a puzzle\'s context', function () {
    seedContent();
    $context = app(EntityWriter::class)->create(EntityKind::Competition, 'Qzx Context Trophy', ['type' => CompetitionType::Cup]);
    Puzzle::query()->get()->each(fn (Puzzle $puzzle) => $puzzle->update(['context_id' => $context->id]));
    expect(Puzzle::query()->whereNull('context_id')->count())->toBe(0);

    $game = startGame();
    $id = $game['id'];
    $bodies = [json_encode($game, JSON_UNESCAPED_UNICODE)];
    foreach (range(0, 9) as $i) {
        $bodies[] = play($id, 'quickfire/answer', ['index' => $i, 'option' => 0])->assertOk()->getContent();
    }
    $bodies[] = test()->getJson('/api/games/current')->assertOk()->getContent();
    $bodies[] = play($id, 'finish')->assertOk()->getContent();

    foreach ($bodies as $body) {
        expect($body)->not->toContain('context')
            ->and($body)->not->toContain('Qzx Context Trophy');
    }
});

it('never sends a Step by Step puzzle\'s difficulty or tags', function () {
    seedContent();
    app(EntityWriter::class)->syncByQid(EntityKind::Club, 'Q990002', 'Qzx Tag Club', [], []);
    $puzzles = Puzzle::query()->where('game', Game::StepByStep)->get();
    $puzzles->each(fn (Puzzle $puzzle) => $puzzle->update(['difficulty' => 3, 'tags' => ['Q990002']]));
    expect(Puzzle::query()->where('game', Game::StepByStep)->whereNotNull('tags')->where('difficulty', 3)->count())
        ->toBe($puzzles->count())->toBeGreaterThan(0)
        ->and(DB::table('puzzle_entities')->where('role', 'tag')->count())->toBe($puzzles->count());

    $game = startGame();
    $id = $game['id'];
    $answer = mb_strtolower(puzzleOf($id, Game::StepByStep)->solution['answer']['text']);
    $opened = play($id, 'steps/next')->assertOk()->json();
    $current = test()->getJson('/api/games/current')->assertOk()->json();

    foreach ([$game, $opened, $current] as $body) {
        $all = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
        // Answers can be visible text of another round, so the answer is looked for in the Step by Step round and
        // the fields outside rounds.
        $steps = mb_strtolower((string) json_encode([array_diff_key($body, ['rounds' => true]), $body['rounds']['steps']], JSON_UNESCAPED_UNICODE));

        expect($all)->not->toContain('"difficulty"')->not->toContain('"tags"')->not->toContain('Qzx Tag Club')->not->toContain('Q990002')
            ->and($steps)->not->toContain($answer);
    }
    expect($opened['rounds']['steps']['view']['clues'])->toHaveCount(2);
});

it('never sends a Quickfire puzzle\'s difficulty or tags', function () {
    seedContent();
    app(EntityWriter::class)->syncByQid(EntityKind::Competition, 'Q990001', 'Qzx Tag Trophy', [], ['type' => CompetitionType::Cup]);
    Puzzle::query()->where('game', Game::Quickfire)->get()
        ->each(fn (Puzzle $puzzle) => $puzzle->update(['difficulty' => 1, 'tags' => ['Q990001']]));
    expect(DB::table('puzzle_entities')->where('role', 'tag')->count())->toBeGreaterThan(0);

    $id = startGame()['id'];
    $bodies = [test()->getJson('/api/games/current')->assertOk()->getContent()];
    foreach (range(0, 9) as $i) {
        $bodies[] = play($id, 'quickfire/answer', ['index' => $i, 'option' => 0])->assertOk()->getContent();
    }
    $bodies[] = play($id, 'finish')->assertOk()->getContent();

    foreach ($bodies as $body) {
        // Other games have a "solution" key of their own (null until revealed): only Quickfire's round is checked for it.
        $quickfire = json_encode(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['rounds']['quickfire'], JSON_THROW_ON_ERROR);

        expect($body)->not->toContain('"difficulty"')
            ->and($body)->not->toContain('"tags"')
            ->and($body)->not->toContain('Q990001')
            ->and($body)->not->toContain('Qzx Tag Trophy')
            ->and($body)->not->toContain('answer_index')
            ->and($quickfire)->not->toContain('"solution"');
    }
});

it('never sends an Associations puzzle\'s difficulty or tags', function () {
    seedContent();
    app(EntityWriter::class)->syncByQid(EntityKind::Club, 'Q990002', 'Qzx Tag Club', [], []);
    Puzzle::query()->where('game', Game::Associations)->get()
        ->each(fn (Puzzle $puzzle) => $puzzle->update(['difficulty' => 3, 'tags' => ['Q990002']]));
    expect(DB::table('puzzle_entities')->where('role', 'tag')->count())->toBeGreaterThan(0);

    $id = startGame()['id'];
    $bodies = [test()->getJson('/api/games/current')->assertOk()->getContent()];
    $bodies[] = play($id, 'associations/open', ['field' => 'A1'])->assertOk()->getContent();
    $bodies[] = play($id, 'associations/guess', ['target' => 'A', 'guess' => 'wrong'])->assertOk()->getContent();
    $bodies[] = test()->getJson('/api/games/current')->assertOk()->getContent();
    $bodies[] = play($id, 'associations/give-up')->assertOk()->getContent();
    $bodies[] = play($id, 'finish')->assertOk()->getContent();

    foreach ($bodies as $body) {
        expect($body)->not->toContain('"difficulty"')
            ->and($body)->not->toContain('"tags"')
            ->and($body)->not->toContain('Q990002')
            ->and($body)->not->toContain('Qzx Tag Club');
    }
});

it('lists finished games on the leaderboard and in the player history', function () {
    seedContent();
    $alice = User::factory()->create(['name' => 'Alice']);
    $bob = User::factory()->create(['name' => 'Bob']);

    $a = startGame($alice);
    $right = (int) puzzlesOf($a['id'], Game::Quickfire)[0]->solution['answer_index'];
    play($a['id'], 'quickfire/answer', ['index' => 0, 'option' => $right]);
    play($a['id'], 'finish');

    $b = startGame($bob);
    foreach (puzzlesOf($b['id'], Game::Quickfire) as $i => $puzzle) {
        play($b['id'], 'quickfire/answer', ['index' => $i, 'option' => $puzzle->solution['answer_index']]);
    }
    play($b['id'], 'finish');
    startGame($bob); // in progress: not listed

    $this->actingAs($alice);
    $board = $this->getJson('/api/leaderboard')->assertOk()->json('data');
    expect(array_column($board, 'name'))->toBe(['Bob', 'Alice'])
        ->and(array_column($board, 'score'))->toBe([100, 10])
        ->and(array_column($board, 'rank'))->toBe([1, 2])
        ->and($board[0]['game_id'])->toBe($b['id'])
        ->and($board[0]['max'])->toBe(190)
        ->and($board[0]['finished_at'])->not->toBeNull();

    $mine = $this->getJson('/api/me/games')->assertOk()->json();
    expect($mine['data'])->toHaveCount(1)
        ->and($mine['total'])->toBe(1)
        ->and($mine['data'][0]['id'])->toBe($a['id'])
        ->and($mine['data'][0]['score'])->toBe(10)
        ->and($mine['data'][0]['max'])->toBe(190)
        ->and($mine['data'][0]['rounds'])->toBe(['longest_word' => 0, 'connections' => 0, 'quickfire' => 10, 'steps' => 0, 'associations' => 0])
        ->and($mine['data'][0]['rounds_max'])->toBe(['longest_word' => 24, 'connections' => 16, 'quickfire' => 100, 'steps' => 20, 'associations' => 30]);
});

it('marks the caller\'s rows on the leaderboard', function () {
    seedContent();
    $alice = User::factory()->create(['name' => 'Alice']);
    $bob = User::factory()->create(['name' => 'Bob']);

    $a = startGame($alice);
    $right = (int) puzzlesOf($a['id'], Game::Quickfire)[0]->solution['answer_index'];
    play($a['id'], 'quickfire/answer', ['index' => 0, 'option' => $right]);
    play($a['id'], 'finish');

    $b = startGame($bob);
    foreach (puzzlesOf($b['id'], Game::Quickfire) as $i => $puzzle) {
        play($b['id'], 'quickfire/answer', ['index' => $i, 'option' => $puzzle->solution['answer_index']]);
    }
    play($b['id'], 'finish');

    $this->actingAs($alice);
    $board = $this->getJson('/api/leaderboard')->assertOk()->json('data');
    expect(array_column($board, 'name'))->toBe(['Bob', 'Alice'])
        ->and(array_column($board, 'is_me'))->toBe([false, true]);
    foreach ($board as $row) {
        expect($row['is_me'])->toBeBool()
            ->and(array_keys($row))->toBe(['rank', 'game_id', 'name', 'score', 'max', 'finished_at', 'is_me']);
    }

    $this->actingAs($bob);
    $board = $this->getJson('/api/leaderboard')->assertOk()->json('data');
    expect(array_column($board, 'is_me'))->toBe([true, false]);
});
