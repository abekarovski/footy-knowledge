<?php

use App\Enums\Game;
use App\Enums\ReportStatus;
use App\Models\ContentReport;
use App\Models\User;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
});

function sendReport(int $playId, string $round, string $target, string $note = 'The answer is wrong.')
{
    return play($playId, 'report', ['round' => $round, 'target' => $target, 'note' => $note]);
}

it('answers 204 with an empty body and stores a pending report', function () {
    $response = sendReport($this->id, 'quickfire', 'q:3', 'Two options are right.')->assertNoContent();

    expect($response->getContent())->toBe('');
    $row = ContentReport::query()->sole();
    expect($row->user_id)->toBe(auth()->id())
        ->and($row->play_id)->toBe($this->id)
        ->and($row->game)->toBe(Game::Quickfire)
        ->and($row->target)->toBe('q:3')
        ->and($row->note)->toBe('Two options are right.')
        ->and($row->status)->toBe(ReportStatus::Pending)
        ->and($row->fresh()->status)->toBe(ReportStatus::Pending);
});

it('resolves Quickfire q:<n> to the puzzle at position n of the round', function (int $n) {
    sendReport($this->id, 'quickfire', "q:{$n}")->assertNoContent();

    expect(ContentReport::query()->sole()->puzzle_id)->toBe(puzzlesOf($this->id, Game::Quickfire)[$n - 1]->id);
})->with([1, 7, 10]);

it('resolves the other puzzle rounds to position 1', function (string $round, Game $game) {
    sendReport($this->id, $round, 'round')->assertNoContent();

    $row = ContentReport::query()->sole();
    expect($row->game)->toBe($game)
        ->and($row->puzzle_id)->toBe(puzzleOf($this->id, $game)->id)
        ->and($row->target)->toBe('round');
})->with([
    ['connections', Game::Connections],
    ['steps', Game::StepByStep],
    ['associations', Game::Associations],
]);

it('stores a Longest Word report without a puzzle and with the word in the note', function (string $word) {
    sendReport($this->id, 'longest_word', "word:{$word}", 'Not a football word.')->assertNoContent();

    $row = ContentReport::query()->sole();
    expect($row->game)->toBe(Game::LongestWord)
        ->and($row->puzzle_id)->toBeNull()
        ->and($row->target)->toBe("word:{$word}")
        ->and($row->note)->toBe("{$word}: Not a football word.");
})->with(['STRIKER', '-']);

it('answers 404 for a game of another player and stores nothing', function () {
    $this->actingAs(User::factory()->create());

    sendReport($this->id, 'quickfire', 'q:1')->assertNotFound();
    sendReport(999999, 'quickfire', 'q:1')->assertNotFound();
    expect(ContentReport::query()->count())->toBe(0);
});

it('answers 401 to guests', function () {
    app('auth')->forgetGuards();

    $this->postJson("/api/games/{$this->id}/report", ['round' => 'steps', 'target' => 'round', 'note' => 'x'])->assertUnauthorized();
});

it('refuses a note longer than 500 characters, and no note', function () {
    sendReport($this->id, 'steps', 'round', str_repeat('a', 501))->assertUnprocessable()->assertJsonValidationErrors('note');
    sendReport($this->id, 'steps', 'round', '')->assertUnprocessable()->assertJsonValidationErrors('note');
    expect(ContentReport::query()->count())->toBe(0);

    sendReport($this->id, 'steps', 'round', str_repeat('a', 500))->assertNoContent();
    expect(ContentReport::query()->sole()->note)->toBe(str_repeat('a', 500));
});

it('refuses a target that does not fit the round', function (string $round, string $target, string $field) {
    sendReport($this->id, $round, $target)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(ContentReport::query()->count())->toBe(0);
})->with([
    ['final', 'round', 'round'],
    ['quickfire', 'round', 'target'],
    ['quickfire', 'q:0', 'target'],
    ['quickfire', 'q:11', 'target'],
    ['quickfire', 'q:01', 'target'],
    ['connections', 'q:1', 'target'],
    ['steps', 'word:GOAL', 'target'],
    ['longest_word', 'round', 'target'],
    ['longest_word', 'word:goal', 'target'],
    ['longest_word', 'word:', 'target'],
    ['longest_word', 'word:'.str_repeat('A', 46), 'target'],
]);

it('throttles reports to 10 a minute per player', function () {
    foreach (range(1, 10) as $_) {
        sendReport($this->id, 'steps', 'round')->assertNoContent();
    }
    sendReport($this->id, 'steps', 'round')->assertTooManyRequests();
    expect(ContentReport::query()->count())->toBe(10);

    // Another player has a limit of their own.
    $game = startGame();
    sendReport($game['id'], 'steps', 'round')->assertNoContent();
});

it('takes reports on a finished game', function () {
    play($this->id, 'finish')->assertOk();

    sendReport($this->id, 'associations', 'round')->assertNoContent();
    expect(ContentReport::query()->count())->toBe(1);
});

it('lists the reports of a status with the puzzle key', function () {
    sendReport($this->id, 'quickfire', 'q:2', 'Option C is also right.')->assertNoContent();
    sendReport($this->id, 'longest_word', 'word:GOAL', 'Should count.')->assertNoContent();
    $label = puzzlesOf($this->id, Game::Quickfire)[1]->label;
    [$quickfire, $word] = ContentReport::query()->orderBy('id')->get()->all();

    $headers = ['ID', 'Created', 'Game', 'Puzzle', 'Target', 'Note'];
    $row = fn ($r, string $puzzle, string $note) => [$r->id, $r->created_at->toDateTimeString(), $r->game->value, $puzzle, $r->target, $note];

    $this->artisan('content:reports --status=pending')
        ->expectsTable($headers, [
            $row($quickfire, $label, 'Option C is also right.'),
            $row($word, '-', 'GOAL: Should count.'),
        ])
        ->assertSuccessful();

    $this->artisan('content:reports')->expectsOutputToContain($label)->assertSuccessful();

    $this->artisan('content:reports --status=fixed')
        ->doesntExpectOutputToContain($label)
        ->doesntExpectOutputToContain('GOAL: Should count.')
        ->expectsOutputToContain('No fixed reports.')
        ->assertSuccessful();

    $quickfire->update(['status' => ReportStatus::Fixed]);
    $this->artisan('content:reports --status=fixed')->expectsOutputToContain($label)->doesntExpectOutputToContain('GOAL: Should count.')->assertSuccessful();
    $this->artisan('content:reports --status=pending')->expectsOutputToContain('GOAL: Should count.')->doesntExpectOutputToContain($label)->assertSuccessful();
    expect($word->fresh()->status)->toBe(ReportStatus::Pending);
});

it('refuses an unknown status', function () {
    $this->artisan('content:reports --status=done')
        ->expectsOutputToContain('Unknown status "done". Use one of: pending, fixed, rejected.')
        ->assertFailed();
});

it('goes with its game when e2e:prune deletes the account', function () {
    sendReport($this->id, 'steps', 'round')->assertNoContent();
    $kept = ContentReport::query()->sole();
    $game = startGame(User::factory()->create(['email' => 'e2e-report@e2e.test']));
    sendReport($game['id'], 'steps', 'round')->assertNoContent();

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 1 e2e account')->assertSuccessful();
    expect(ContentReport::query()->pluck('id')->all())->toBe([$kept->id]);
});
