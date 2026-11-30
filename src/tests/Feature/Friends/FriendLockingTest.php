<?php

use App\Accounts\AccountDeleter;
use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// The lock order every friends write takes (App\Friends\FriendGraph) and the account delete takes
// (App\Accounts\AccountDeleter): the users rows first, in id order, then locking reads of the rows the write decides
// on. Two requests racing each other can't be run in one test process, so these tests check the order of the
// statements each transaction sends; the outcomes the order guarantees are checked sequentially below.

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');

    $this->me = User::factory()->create(['name' => 'Sam Keeper', 'email' => 'sam@example.com', 'password' => 'secret123']);
    $this->ana = User::factory()->create(['name' => 'Ana Winger', 'email' => 'ana@example.com']);
    $this->actingAs($this->me);
});

/**
 * Runs the call and returns the statements of every transaction it opened (inside the test's own), each statement
 * as [sql, bindings]. A transaction nested in one of them (a savepoint) counts as part of it.
 *
 * @return list<list<array{string, array<int, mixed>}>>
 */
function friendsLockingTransactions(Closure $call): array
{
    $transactions = [];
    $depth = 0;
    Event::listen(TransactionBeginning::class, function () use (&$transactions, &$depth): void {
        if ($depth === 0) {
            $transactions[] = [];
        }
        $depth++;
    });
    $close = function () use (&$depth): void {
        $depth = max(0, $depth - 1);
    };
    Event::listen(TransactionCommitted::class, $close);
    Event::listen(TransactionRolledBack::class, $close);
    DB::listen(function (QueryExecuted $query) use (&$transactions, &$depth): void {
        if ($depth > 0) {
            $transactions[array_key_last($transactions)][] = [$query->sql, $query->bindings];
        }
    });

    $call();

    return $transactions;
}

/**
 * The one transaction starts with the users lock on exactly these ids, in id order, and reads every friend_requests
 * and friendships row it selects with a locking read.
 *
 * @param  list<list<array{string, array<int, mixed>}>>  $transactions
 * @param  list<int>  $userIds
 */
function friendsLockingExpect(array $transactions, array $userIds): void
{
    expect($transactions)->toHaveCount(1);
    $statements = $transactions[0];
    expect($statements)->not->toBeEmpty();

    [$sql, $bindings] = $statements[0];
    sort($bindings);
    sort($userIds);
    expect($sql)->toStartWith('select')
        ->toContain('from `users` where `id` in')
        ->toContain('order by `id` asc')
        ->toEndWith('for update')
        ->and($bindings)->toBe($userIds);

    $decisions = array_filter(
        $statements,
        fn (array $s) => str_starts_with($s[0], 'select') && preg_match('/`(friend_requests|friendships)`/', $s[0]) === 1,
    );
    expect($decisions)->not->toBeEmpty();
    foreach ($decisions as [$sql]) {
        expect($sql)->toEndWith('for update');
    }
}

it('locks both users rows first, then reads with locking reads, on a send that creates a request', function () {
    $this->actingAs($this->ana);

    $transactions = friendsLockingTransactions(
        fn () => $this->postJson('/api/friends/requests', ['user_id' => $this->me->id])->assertCreated(),
    );

    friendsLockingExpect($transactions, [$this->me->id, $this->ana->id]);
});

it('locks both users rows first, then reads with locking reads, on a send that accepts their request', function () {
    FriendRequest::query()->create(['sender_id' => $this->ana->id, 'receiver_id' => $this->me->id]);

    $transactions = friendsLockingTransactions(
        fn () => $this->postJson('/api/friends/requests', ['email' => 'ana@example.com'])->assertOk(),
    );

    friendsLockingExpect($transactions, [$this->me->id, $this->ana->id]);
});

it('locks both users rows first, then reads with locking reads, on a send that is refused', function () {
    FriendRequest::query()->create(['sender_id' => $this->me->id, 'receiver_id' => $this->ana->id]);

    $transactions = friendsLockingTransactions(
        fn () => $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertUnprocessable(),
    );

    friendsLockingExpect($transactions, [$this->me->id, $this->ana->id]);
});

it('locks both users rows first, then reads with locking reads, on an accept', function () {
    $request = FriendRequest::query()->create(['sender_id' => $this->ana->id, 'receiver_id' => $this->me->id]);

    $transactions = friendsLockingTransactions(
        fn () => $this->postJson("/api/friends/requests/{$request->id}/accept")->assertOk(),
    );

    friendsLockingExpect($transactions, [$this->me->id, $this->ana->id]);
});

it('locks both users rows first, then reads with locking reads, on a decline', function () {
    $request = FriendRequest::query()->create(['sender_id' => $this->ana->id, 'receiver_id' => $this->me->id]);

    $transactions = friendsLockingTransactions(
        fn () => $this->postJson("/api/friends/requests/{$request->id}/decline")->assertOk(),
    );

    friendsLockingExpect($transactions, [$this->me->id, $this->ana->id]);
});

it('locks both users rows first, then reads with locking reads, on a cancel', function () {
    $request = FriendRequest::query()->create(['sender_id' => $this->me->id, 'receiver_id' => $this->ana->id]);

    $transactions = friendsLockingTransactions(
        fn () => $this->deleteJson("/api/friends/requests/{$request->id}")->assertNoContent(),
    );

    friendsLockingExpect($transactions, [$this->me->id, $this->ana->id]);
});

it('locks both users rows first, then reads with locking reads, on a remove', function () {
    [$one, $two] = Friendship::pair($this->me->id, $this->ana->id);
    Friendship::query()->create(['user_one_id' => $one, 'user_two_id' => $two]);

    $transactions = friendsLockingTransactions(
        fn () => $this->deleteJson("/api/friends/{$this->ana->id}")->assertNoContent(),
    );

    friendsLockingExpect($transactions, [$this->me->id, $this->ana->id]);
});

it('locks the deleted users row before anything else in the account delete', function () {
    FriendRequest::query()->create(['sender_id' => $this->ana->id, 'receiver_id' => $this->me->id]);

    $transactions = friendsLockingTransactions(fn () => app(AccountDeleter::class)->delete($this->me));

    expect($transactions)->toHaveCount(1);
    [$sql, $bindings] = $transactions[0][0];
    expect($sql)->toStartWith('select')
        ->toContain('from `users` where')
        ->toEndWith('for update')
        ->and($bindings)->toBe([$this->me->id]);
});

it('locks the purged users rows, in id order, before anything else in e2e:prune', function () {
    $bo = User::factory()->create();
    FriendRequest::query()->create(['sender_id' => $this->ana->id, 'receiver_id' => $this->me->id]);

    $transactions = friendsLockingTransactions(fn () => app(AccountDeleter::class)->purge([$bo->id, $this->me->id]));

    expect($transactions)->toHaveCount(1);
    [$sql, $bindings] = $transactions[0][0];
    sort($bindings);
    expect($sql)->toStartWith('select')
        ->toContain('from `users` where `id` in')
        ->toContain('order by `id` asc')
        ->toEndWith('for update')
        ->and($bindings)->toBe([$this->me->id, $bo->id]);
});

// What the lock order guarantees, reached one request after the other.

it('lets the other player send a new request after the sender cancelled, without making them friends', function () {
    $request = FriendRequest::query()->create(['sender_id' => $this->me->id, 'receiver_id' => $this->ana->id]);
    $this->deleteJson("/api/friends/requests/{$request->id}")->assertNoContent();

    $this->actingAs($this->ana);
    $this->postJson('/api/friends/requests', ['user_id' => $this->me->id])
        ->assertCreated()
        ->assertJsonPath('request.status', 'pending');

    expect(Friendship::query()->count())->toBe(0)
        ->and(FriendRequest::query()->sole()->only(['sender_id', 'receiver_id']))
        ->toBe(['sender_id' => $this->ana->id, 'receiver_id' => $this->me->id]);
});

it('answers a send to a player whose account goes while the send runs like an unknown player', function () {
    // The account is deleted right after the send looked the player up, before its transaction starts.
    $deleted = false;
    User::retrieved(function (User $user) use (&$deleted): void {
        if (! $deleted && $user->id === $this->ana->id) {
            $deleted = true;
            app(AccountDeleter::class)->delete($user);
        }
    });

    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => 'No player matches that email or id.']);

    expect($deleted)->toBeTrue()
        ->and(FriendRequest::query()->count())->toBe(0)
        ->and(User::query()->find($this->ana->id))->toBeNull();
});

it('answers 404 to an accept when the sender\'s account goes while the accept runs', function () {
    $request = FriendRequest::query()->create(['sender_id' => $this->ana->id, 'receiver_id' => $this->me->id]);
    $deleted = false;
    FriendRequest::retrieved(function (FriendRequest $found) use (&$deleted): void {
        if (! $deleted) {
            $deleted = true;
            app(AccountDeleter::class)->delete(User::query()->findOrFail($found->sender_id));
        }
    });

    $this->postJson("/api/friends/requests/{$request->id}/accept")
        ->assertNotFound()
        ->assertExactJson(['message' => 'Request not found.']);

    expect($deleted)->toBeTrue()
        ->and(Friendship::query()->count())->toBe(0)
        ->and(FriendRequest::query()->count())->toBe(0);
});

it('answers a send to a player who deleted their account like an unknown player', function () {
    $id = $this->ana->id;
    $this->actingAs($this->ana);
    $this->deleteJson('/api/account', ['current_password' => 'password'])->assertNoContent();

    $this->actingAs($this->me);
    $this->postJson('/api/friends/requests', ['user_id' => $id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => 'No player matches that email or id.']);
    $this->postJson('/api/friends/requests', ['email' => 'ana@example.com'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => 'No player matches that email or id.']);

    expect(FriendRequest::query()->count())->toBe(0);
});
