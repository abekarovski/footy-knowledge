<?php

use App\Catalogue\EntityWriter;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleCategory;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Models\Guess;
use App\Models\Puzzle;
use App\Puzzles\ConnectionsSchema;
use Illuminate\Support\Str;
use Random\Randomizer;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    $round = playRoundOf($this->id, Game::Connections)->round;
    $this->tokens = array_values($round->secret['tokens']);
    $this->puzzle = puzzleOf($this->id, Game::Connections);
});

function cn(array $game): array
{
    return $game['rounds']['connections'];
}

/** A puzzle of ten pairs, the size before #86: saved quietly, because the validator now refuses it. */
function cnLegacyPuzzle(PuzzleStatus $status = PuzzleStatus::Published): Puzzle
{
    $answer = fn (string $text) => ['text' => $text, 'entity_id' => null];
    $puzzle = new Puzzle([
        'game' => Game::Connections, 'source' => PuzzleSource::Authored, 'status' => $status,
        'content' => ['title' => 'Ten old pairs'],
        'solution' => ['pairs' => array_map(fn (int $i) => ['left' => $answer("Old left $i"), 'right' => $answer("Old right $i")], range(0, 9))],
    ]);
    $puzzle->saveQuietly();

    return $puzzle;
}

/**
 * Turns the play's Connections round into one started before #86: ten pairs, ten tokens, ten right positions. Its
 * puzzle is retired, so no later draw in the test can pick it.
 *
 * @return list<string> the tokens in pair order
 */
function cnLegacyRound(int $playId): array
{
    $round = playRoundOf($playId, Game::Connections)->round;
    $tokens = array_map(fn () => Str::random(12), range(0, 9));
    $round->forceFill([
        'payload' => ['right_order' => (new Randomizer)->shuffleArray(range(0, 9))],
        'secret' => ['tokens' => $tokens],
    ])->saveQuietly();
    $round->roundPuzzles()->update(['puzzle_id' => cnLegacyPuzzle(PuzzleStatus::Retired)->id]);

    return $tokens;
}

it('shows the puzzle title and eight items a side, the right side shuffled behind opaque ids', function () {
    $view = cn($this->game)['view'];
    $pairs = $this->puzzle->solution['pairs'];
    $order = playRoundOf($this->id, Game::Connections)->round->payload['right_order'];

    expect($view['title'])->toBe($this->puzzle->content['title'])
        ->and($view['left'])->toHaveCount(8)
        ->and(array_column($view['left'], 'id'))->toBe(range(0, ConnectionsSchema::PAIRS - 1))
        ->and(array_column($view['left'], 'text'))->toBe(array_map(fn ($p) => $p['left']['text'], $pairs))
        ->and($view['right'])->toHaveCount(8)
        ->and(array_column($view['right'], 'id'))->each->not->toBeNumeric()
        ->and(array_column($view['right'], 'text'))->toBe(array_map(fn (int $i) => $pairs[$i]['right']['text'], $order))
        ->and($order)->toEqualCanonicalizing(range(0, ConnectionsSchema::PAIRS - 1))
        ->and($view['remaining'])->toBe(8)
        ->and($view['solution'])->toBeNull();
});

it('scores a right link with 2 points and marks both sides', function () {
    $round = cn(play($this->id, 'connections/match', ['left_id' => 3, 'right_id' => $this->tokens[3]])->assertOk()->json());

    expect($round['score'])->toBe(2)
        ->and($round['view']['left'][3]['result'])->toBe('ok')
        ->and(collect($round['view']['right'])->firstWhere('id', $this->tokens[3])['linked'])->toBe(3);

    $guess = Guess::query()->sole();
    expect($guess->target)->toBe('pair:3')
        ->and($guess->input)->toBe($this->puzzle->solution['pairs'][3]['right']['text'])
        ->and($guess->accepted)->toBeTrue()
        ->and($guess->points)->toBe(2);
});

it('gives one try per left item', function () {
    $round = cn(play($this->id, 'connections/match', ['left_id' => 0, 'right_id' => $this->tokens[1]])->assertOk()->json());
    expect($round['score'])->toBe(0)->and($round['view']['left'][0]['result'])->toBe('miss');

    play($this->id, 'connections/match', ['left_id' => 0, 'right_id' => $this->tokens[0]])->assertConflict();
    // A right item that was picked wrongly is still free.
    expect(cn(play($this->id, 'connections/match', ['left_id' => 1, 'right_id' => $this->tokens[1]])->json())['score'])->toBe(2);
    play($this->id, 'connections/match', ['left_id' => 2, 'right_id' => $this->tokens[1]])->assertConflict();
});

it('refuses unknown items', function () {
    play($this->id, 'connections/match', ['left_id' => ConnectionsSchema::PAIRS, 'right_id' => $this->tokens[0]])->assertUnprocessable();
    play($this->id, 'connections/match', ['left_id' => 0, 'right_id' => 'nope'])->assertUnprocessable();
    play($this->id, 'connections/match', [])->assertUnprocessable()->assertJsonValidationErrors(['left_id', 'right_id']);
});

it('finishes with every unlinked item missed and reveals the solution', function () {
    play($this->id, 'connections/match', ['left_id' => 5, 'right_id' => $this->tokens[5]]);
    $round = cn(play($this->id, 'connections/finish')->assertOk()->json());

    expect($round['completed'])->toBeTrue()->and($round['score'])->toBe(2);
    expect(collect($round['view']['left'])->pluck('result')->countBy()->all())->toEqual(['ok' => 1, 'miss' => 7])
        ->and($round['view']['solution'])->toBe($this->tokens);

    play($this->id, 'connections/finish')->assertConflict();
    play($this->id, 'connections/match', ['left_id' => 0, 'right_id' => $this->tokens[0]])->assertConflict();
});

it('ends on its own after the eighth try', function () {
    foreach (range(0, ConnectionsSchema::PAIRS - 1) as $i) {
        $game = play($this->id, 'connections/match', ['left_id' => $i, 'right_id' => $this->tokens[$i]])->assertOk()->json();
        expect(cn($game)['completed'])->toBe($i === 7);
    }

    expect(cn($game)['score'])->toBe(16)->and($game['total'])->toBe(16)->and(cn($game)['max'])->toBe(16);
});

it('sizes a new round from the puzzle it picks, so a published puzzle of ten pairs still gives ten', function () {
    Puzzle::query()->where('game', Game::Connections)->update(['status' => PuzzleStatus::Retired]);
    $legacy = cnLegacyPuzzle();

    $game = startGame();
    $view = cn($game)['view'];

    expect(puzzleOf($game['id'], Game::Connections)->id)->toBe($legacy->id)
        ->and($view['left'])->toHaveCount(10)
        ->and($view['right'])->toHaveCount(10)
        ->and($view['remaining'])->toBe(10)
        ->and(cn($game)['max'])->toBe(20)
        ->and($game['max'])->toBe(194);
});

it('finishes a round of ten pairs from before the change and keeps its maximum afterwards', function () {
    $tokens = cnLegacyRound($this->id);

    $game = $this->getJson("/api/games/{$this->id}")->assertOk()->json();
    expect(cn($game)['view']['left'])->toHaveCount(10)
        ->and(cn($game)['view']['right'])->toHaveCount(10)
        ->and(cn($game)['view']['remaining'])->toBe(10)
        ->and(cn($game)['max'])->toBe(20)
        ->and($game['max'])->toBe(194);

    foreach (range(0, 9) as $i) {
        $game = play($this->id, 'connections/match', ['left_id' => $i, 'right_id' => $tokens[$i]])->assertOk()->json();
        expect(cn($game)['completed'])->toBe($i === 9)->and(cn($game)['view']['remaining'])->toBe(9 - $i);
    }
    expect(cn($game)['score'])->toBe(20)->and($game['total'])->toBe(20);

    play($this->id, 'finish')->assertOk()->assertJsonPath('total', 20)->assertJsonPath('max', 194)
        ->assertJsonPath('rounds.connections.max', 20);

    $row = $this->getJson('/api/me/games')->assertOk()->json('data.0');
    expect($row['score'])->toBe(20)
        ->and($row['max'])->toBe(194)
        ->and($row['rounds_max'])->toBe(['longest_word' => 24, 'connections' => 20, 'quickfire' => 100, 'steps' => 20, 'associations' => 30]);
    expect($this->getJson('/api/leaderboard')->assertOk()->json('data.0.max'))->toBe(194);

    $next = $this->postJson('/api/games')->assertCreated()->json();
    expect($next['max'])->toBe(190)->and(cn($next)['max'])->toBe(16)->and(cn($next)['view']['left'])->toHaveCount(8);
});

it('gives a single play of ten pairs its own maximum in the game\'s history and leaderboard', function () {
    $single = startSingle('connections');
    $tokens = cnLegacyRound($single['id']);
    play($single['id'], 'connections/match', ['left_id' => 9, 'right_id' => $tokens[9]])->assertOk();
    play($single['id'], 'finish')->assertOk()->assertJsonPath('max', 20)->assertJsonPath('total', 2);

    $stats = $this->getJson('/api/single-games/connections')->assertOk()->json();
    expect($stats['max'])->toBe(16)
        ->and($stats['history'][0]['score'])->toBe(2)
        ->and($stats['history'][0]['max'])->toBe(20)
        ->and($this->getJson('/api/single-games/connections/leaderboard')->assertOk()->json('data.0.max'))->toBe(20);
});

it('never sends a generated puzzle\'s category, pairs, tokens or entity ids', function () {
    Puzzle::query()->where('game', Game::Connections)->update(['status' => PuzzleStatus::Retired]);
    $writer = app(EntityWriter::class);
    $answer = fn (string $name) => ['text' => $name, 'entity_id' => $writer->create(EntityKind::Club, $name)->id];
    $puzzle = Puzzle::query()->create([
        'game' => Game::Connections, 'category' => PuzzleCategory::ClubCity, 'source' => PuzzleSource::Generated,
        'status' => PuzzleStatus::Published, 'difficulty' => 3,
        'content' => ['title' => PuzzleCategory::ClubCity->title()],
        'solution' => ['pairs' => array_map(fn (int $i) => ['left' => $answer("Gen club $i"), 'right' => $answer("Gen city $i")], range(1, ConnectionsSchema::PAIRS))],
    ]);

    $game = startGame();
    $id = $game['id'];
    expect(puzzleOf($id, Game::Connections)->id)->toBe($puzzle->id);
    $tokens = array_values(playRoundOf($id, Game::Connections)->round->secret['tokens']);
    $linked = play($id, 'connections/match', ['left_id' => 0, 'right_id' => $tokens[0]])->assertOk()->json();

    foreach ([$game, $this->getJson("/api/games/{$id}")->assertOk()->json(), $linked] as $body) {
        expect(cn($body)['view']['solution'])->toBeNull();
        $json = json_encode($body, JSON_THROW_ON_ERROR);
        foreach (['category', 'club_city', '"pairs"', '"tokens"', 'entity_id'] as $leak) {
            expect($json)->not->toContain($leak);
        }
    }

    expect(cn(play($id, 'connections/finish')->assertOk()->json())['view']['solution'])->toBe($tokens);
});
