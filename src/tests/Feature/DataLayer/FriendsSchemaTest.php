<?php

use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->a = User::factory()->create();
    $this->b = User::factory()->create();
});

it('orders a pair of ids lower first', function () {
    expect(Friendship::pair(7, 3))->toBe([3, 7])
        ->and(Friendship::pair(3, 7))->toBe([3, 7]);
});

it('stores a friendship once per pair', function () {
    [$one, $two] = Friendship::pair($this->a->id, $this->b->id);
    DB::table('friendships')->insert(['user_one_id' => $one, 'user_two_id' => $two]);

    expect(fn () => DB::table('friendships')->insert(['user_one_id' => $one, 'user_two_id' => $two]))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('refuses a friendship with the higher id first, so the reversed pair cannot be stored', function () {
    [$one, $two] = Friendship::pair($this->a->id, $this->b->id);
    DB::table('friendships')->insert(['user_one_id' => $one, 'user_two_id' => $two]);

    expect(fn () => DB::table('friendships')->insert(['user_one_id' => $two, 'user_two_id' => $one]))
        ->toThrow(QueryException::class, 'Check constraint')
        ->and(fn () => DB::table('friendships')->insert(['user_one_id' => $one, 'user_two_id' => $one]))
        ->toThrow(QueryException::class, 'Check constraint')
        ->and(Friendship::query()->count())->toBe(1);
});

it('refuses a request to yourself and a second request from the same sender to the same receiver', function () {
    expect(fn () => DB::table('friend_requests')->insert(['sender_id' => $this->a->id, 'receiver_id' => $this->a->id]))
        ->toThrow(QueryException::class, 'Check constraint');

    FriendRequest::query()->create(['sender_id' => $this->a->id, 'receiver_id' => $this->b->id]);
    expect(fn () => DB::table('friend_requests')->insert(['sender_id' => $this->a->id, 'receiver_id' => $this->b->id]))
        ->toThrow(QueryException::class, 'Duplicate entry')
        ->and(FriendRequest::query()->count())->toBe(1);
});

it('refuses friend rows that point at no user', function () {
    expect(fn () => DB::table('friend_requests')->insert(['sender_id' => $this->a->id, 'receiver_id' => $this->b->id + 1000]))
        ->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and(fn () => DB::table('friendships')->insert(['user_one_id' => $this->a->id, 'user_two_id' => $this->b->id + 1000]))
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});
