<?php

use App\Enums\DuelEndReason;
use App\Models\Duel;
use App\Models\User;

beforeEach(function () {
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->c = User::factory()->create(['name' => 'Cat Gamma']);
});

/**
 * A finished battle without playing it: the challenger wins 50-25, completed at $finishedAt unless $columns say
 * otherwise.
 *
 * @param  array<string, mixed>  $columns
 */
function pairDuel(User $challenger, User $opponent, string $finishedAt, array $columns = []): Duel
{
    $duel = accountDuel($challenger, $opponent, $challenger);
    $duel->update(['finished_at' => $finishedAt, 'end_reason' => DuelEndReason::Completed, ...$columns]);

    return $duel;
}

const HISTORY_ROW_KEYS = ['id', 'opponent', 'my_total', 'opponent_total', 'outcome', 'reason', 'finished_at', 'rounds', 'rounds_max'];

it('lists only the battles between the caller and that opponent, and every battle without the filter', function () {
    $ab1 = pairDuel($this->a, $this->b, '2026-11-01 10:00:00');
    $ac1 = pairDuel($this->a, $this->c, '2026-11-02 10:00:00');
    $ba1 = pairDuel($this->b, $this->a, '2026-11-03 10:00:00');
    $ca1 = pairDuel($this->c, $this->a, '2026-11-04 10:00:00');
    $ab2 = pairDuel($this->a, $this->b, '2026-11-05 10:00:00');

    $filtered = $this->actingAs($this->a)->getJson("/api/me/versus?opponent={$this->b->id}")->assertOk();
    $all = $this->actingAs($this->a)->getJson('/api/me/versus')->assertOk();

    expect(array_column($filtered->json('data'), 'id'))->toBe([$ab2->id, $ba1->id, $ab1->id])
        ->and($filtered->json('total'))->toBe(3)
        ->and(array_column($all->json('data'), 'id'))->toBe([$ab2->id, $ca1->id, $ba1->id, $ac1->id, $ab1->id])
        ->and($all->json('total'))->toBe(5)
        ->and($all->json('next_page_url'))->toBeNull()
        ->and($all->json('first_page_url'))->not->toContain('opponent');
});

it('answers the filtered history in the same shape as the unfiltered one', function () {
    pairDuel($this->b, $this->a, '2026-11-01 10:00:00');

    $filtered = $this->actingAs($this->a)->getJson("/api/me/versus?opponent={$this->b->id}")->assertOk();
    $all = $this->actingAs($this->a)->getJson('/api/me/versus')->assertOk();
    $row = $filtered->json('data.0');

    expect(array_keys($filtered->json()))->toBe(array_keys($all->json()))
        ->and(array_keys($row))->toBe(HISTORY_ROW_KEYS)
        ->and($row['opponent'])->toBe(['id' => $this->b->id, 'name' => 'Ben Beta'])
        ->and($row['my_total'])->toBe(25)
        ->and($row['opponent_total'])->toBe(50)
        ->and($row['outcome'])->toBe('loss')
        ->and($row['reason'])->toBe('completed')
        ->and($row['finished_at'])->toBeString()
        ->and($row)->toBe($all->json('data.0'));
});

it('orders by finish time then id, newest first, and pages 10 at a time keeping the filter', function () {
    $ids = [];
    foreach (range(1, 10) as $day) {
        $ids[] = pairDuel($day % 2 ? $this->a : $this->b, $day % 2 ? $this->b : $this->a, sprintf('2026-11-%02d 10:00:00', $day))->id;
    }
    // Two battles finished at the same moment, the newest of all: the higher id comes first.
    $tieLow = pairDuel($this->a, $this->b, '2026-11-20 10:00:00');
    $tieHigh = pairDuel($this->b, $this->a, '2026-11-20 10:00:00');
    // Noise against another player, in between.
    pairDuel($this->a, $this->c, '2026-11-15 10:00:00');

    $first = $this->actingAs($this->a)->getJson("/api/me/versus?opponent={$this->b->id}")->assertOk();
    $second = $this->actingAs($this->a)->getJson("/api/me/versus?opponent={$this->b->id}&page=2")->assertOk();
    $firstRows = $first->json('data');
    $secondRows = $second->json('data');

    $finished = array_column($firstRows, 'finished_at');
    $sorted = $finished;
    rsort($sorted);

    expect(count($firstRows))->toBe(10)
        ->and(array_slice(array_column($firstRows, 'id'), 0, 2))->toBe([$tieHigh->id, $tieLow->id])
        ->and($finished)->toBe($sorted)
        ->and(array_column($secondRows, 'id'))->toBe([$ids[1], $ids[0]])
        ->and(max(array_column($secondRows, 'finished_at')) < min($finished))->toBeTrue()
        ->and($first->json('last_page'))->toBe(2)
        ->and($first->json('per_page'))->toBe(10)
        ->and($first->json('total'))->toBe(12)
        ->and($first->json('next_page_url'))->toContain("opponent={$this->b->id}")
        ->and($second->json('prev_page_url'))->toContain("opponent={$this->b->id}");
});

it('includes abandoned and forfeited battles against that opponent', function () {
    $abandoned = pairDuel($this->a, $this->b, '2026-11-02 10:00:00', ['end_reason' => DuelEndReason::Abandoned, 'winner_id' => null]);
    $forfeit = pairDuel($this->b, $this->a, '2026-11-01 10:00:00', ['end_reason' => DuelEndReason::Forfeit, 'forfeited_by' => $this->a->id, 'winner_id' => $this->b->id]);

    $rows = $this->actingAs($this->a)->getJson("/api/me/versus?opponent={$this->b->id}")->assertOk()->json('data');

    expect(array_column($rows, 'id'))->toBe([$abandoned->id, $forfeit->id])
        ->and(array_column($rows, 'outcome'))->toBe(['abandoned', 'forfeit'])
        ->and(array_column($rows, 'reason'))->toBe(['abandoned', 'forfeit']);
});

it('answers 200 with an empty list for a player without battles, an unknown id and the caller\'s own id', function () {
    pairDuel($this->a, $this->b, '2026-11-01 10:00:00');
    pairDuel($this->b, $this->a, '2026-11-02 10:00:00');

    foreach ([$this->c->id, User::query()->withTrashed()->max('id') + 1000, $this->a->id] as $opponent) {
        $response = $this->actingAs($this->a)->getJson("/api/me/versus?opponent={$opponent}")->assertOk();

        expect($response->json('data'))->toBe([])
            ->and($response->json('total'))->toBe(0);
    }
});

it('refuses an opponent that is not a positive integer', function (string $query) {
    $this->actingAs($this->a)->getJson("/api/me/versus?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['opponent']);
})->with([
    'zero' => 'opponent=0',
    'negative' => 'opponent=-3',
    'letters' => 'opponent=abc',
    'decimal' => 'opponent=1.5',
    'empty' => 'opponent=',
    'array' => 'opponent[]=1',
]);

it('never lists a battle between two other players', function () {
    $mine = pairDuel($this->a, $this->b, '2026-11-01 10:00:00');
    pairDuel($this->b, $this->c, '2026-11-02 10:00:00');
    pairDuel($this->c, $this->b, '2026-11-03 10:00:00');

    expect(array_column($this->actingAs($this->a)->getJson('/api/me/versus')->assertOk()->json('data'), 'id'))->toBe([$mine->id])
        ->and(array_column($this->actingAs($this->a)->getJson("/api/me/versus?opponent={$this->b->id}")->assertOk()->json('data'), 'id'))->toBe([$mine->id])
        ->and($this->actingAs($this->a)->getJson("/api/me/versus?opponent={$this->c->id}")->assertOk()->json('data'))->toBe([]);
});

it('refuses the filtered history to a guest', function () {
    $this->getJson('/api/me/versus?opponent=1')->assertUnauthorized();
});
