<?php

use App\Accounts\AccountDeleter;
use App\Enums\DuelEndReason;
use App\Enums\RoundSetKind;
use App\Game\Rounds\Rounds;
use App\Models\Duel;
use App\Models\Friendship;
use App\Models\Play;
use App\Models\RoundSet;
use App\Models\User;
use App\Versus\DuelReferee;
use App\Versus\VersusService;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    seedContent();
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');

    $this->me = User::factory()->create(['name' => 'Sam Keeper', 'email' => 'sam@example.com']);
    $this->friend = User::factory()->create(['name' => 'Ana Winger', 'email' => 'ana@example.com']);
    $this->third = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    friendStatsBefriend($this->me, $this->friend);
    $this->actingAs($this->me);
});

function friendStatsBefriend(User $a, User $b): void
{
    [$one, $two] = Friendship::pair($a->id, $b->id);
    Friendship::query()->create(['user_one_id' => $one, 'user_two_id' => $two]);
}

/** A finished single play of one game for the user: Quickfire scores 10 per right answer, Step by Step 20 or 0. */
function friendStatsSingle(User $user, string $key, int $right = 0): int
{
    $game = startSingle($key, $user);
    if ($key === 'quickfire') {
        foreach (array_slice(puzzlesOf($game['id'], App\Enums\Game::Quickfire), 0, $right) as $i => $puzzle) {
            play($game['id'], 'quickfire/answer', ['index' => $i, 'option' => $puzzle->solution['answer_index']])->assertOk();
        }
    }
    if ($key === 'steps' && $right > 0) {
        play($game['id'], 'steps/guess', ['guess' => puzzleOf($game['id'], App\Enums\Game::StepByStep)->solution['answer']['text']])->assertOk();
    }
    play($game['id'], 'finish')->assertOk();

    return $game['id'];
}

/** A finished battle: a scores $x Quickfire answers, b scores $y, both open Full Time. */
function friendStatsDuel(User $a, User $b, int $x, int $y): Duel
{
    $duel = startDuel($a, $b);
    duelScore($duel, $a, $x);
    duelScore($duel, $b, $y);
    duelFinish($duel, $a);
    duelFinish($duel, $b);

    return $duel;
}

/**
 * Every key at any depth of a JSON body.
 *
 * @return list<string|int>
 */
function friendStatsKeys(mixed $json): array
{
    if (! is_array($json)) {
        return [];
    }
    $keys = [];
    foreach ($json as $key => $value) {
        $keys[] = $key;
        array_push($keys, ...friendStatsKeys($value));
    }

    return $keys;
}

/** The request as the given player: the play helpers switch the acting user, so every call goes through here. */
function friendStatsGet(User $me, User|int $friend): TestResponse
{
    test()->actingAs($me);

    return test()->getJson('/api/friends/'.($friend instanceof User ? $friend->id : $friend).'/stats');
}

const FRIEND_STATS_KEYS = ['longest_word', 'connections', 'quickfire', 'steps', 'associations'];

it('answers friend, you and versus for a pair that never played', function () {
    $response = friendStatsGet($this->me, $this->friend)->assertOk();
    $json = $response->json();

    $empty = ['played' => 0, 'best' => null, 'average' => null];
    $singles = [];
    foreach (FRIEND_STATS_KEYS as $key) {
        $singles[$key] = ['max' => Rounds::forKey($key)->max(), 'best' => null];
    }

    expect(array_keys($json))->toBe(['friend', 'you', 'versus'])
        ->and(array_keys($json['friend']))->toBe(['id', 'name', 'matches', 'singles'])
        ->and($json['friend']['id'])->toBe($this->friend->id)
        ->and($json['friend']['name'])->toBe('Ana Winger')
        ->and(array_keys($json['you']))->toBe(['matches', 'singles'])
        ->and(array_keys($json['friend']['singles']))->toBe(FRIEND_STATS_KEYS)
        ->and(array_keys($json['you']['singles']))->toBe(FRIEND_STATS_KEYS)
        ->and($json['friend']['singles'])->toBe($singles)
        ->and($json['you']['singles'])->toBe($singles)
        ->and($json['friend']['matches'])->toBe($empty)
        ->and($json['you']['matches'])->toBe($empty)
        ->and($json['versus'])->toBe(['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0]);
});

it('counts finished matches of the player only, the average as a float', function () {
    finishGameWithRightAnswers($this->me, 1);
    finishGameWithRightAnswers($this->me, 10);
    $open = startGame($this->me);
    play($open['id'], 'quickfire/answer', [
        'index' => 0,
        'option' => puzzlesOf($open['id'], App\Enums\Game::Quickfire)[0]->solution['answer_index'],
    ])->assertOk();

    finishGameWithRightAnswers($this->friend, 3);
    friendStatsSingle($this->friend, 'quickfire', 9);
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);
    Play::query()->create(['user_id' => $this->friend->id, 'round_set_id' => $set->id, 'started_at' => now(), 'total_score' => 150, 'finished_at' => now()]);

    finishGameWithRightAnswers($this->third, 6);

    $response = friendStatsGet($this->me, $this->friend)->assertOk();

    expect($response->json('you.matches'))->toBe(['played' => 2, 'best' => 100, 'average' => 55.0])
        ->and($response->json('friend.matches'))->toBe(['played' => 1, 'best' => 30, 'average' => 30.0])
        ->and($response->getContent())->toContain('"average":55.0')
        ->and($response->getContent())->toContain('"average":30.0');
});

it('answers the best finished single play of each game', function () {
    friendStatsSingle($this->friend, 'quickfire', 3);
    friendStatsSingle($this->friend, 'quickfire', 7);
    friendStatsSingle($this->friend, 'steps', 1);
    finishGameWithRightAnswers($this->friend, 10);
    startSingle('quickfire', $this->friend);

    $response = friendStatsGet($this->me, $this->friend)->assertOk();

    expect($response->json('friend.singles.quickfire.best'))->toBe(70)
        ->and($response->json('friend.singles.steps.best'))->toBe(20)
        ->and($response->json('friend.singles.longest_word.best'))->toBeNull()
        ->and($response->json('friend.singles.connections.best'))->toBeNull()
        ->and($response->json('friend.singles.associations.best'))->toBeNull()
        ->and($response->json('friend.singles.quickfire.max'))->toBe(Rounds::forKey('quickfire')->max())
        ->and(collect($response->json('you.singles'))->pluck('best')->filter(fn ($best) => $best !== null))->toBeEmpty();
});

it('gives the caller the same figures as their own stats endpoints', function () {
    finishGameWithRightAnswers($this->me, 2);
    finishGameWithRightAnswers($this->me, 5);
    friendStatsSingle($this->me, 'quickfire', 4);
    friendStatsSingle($this->me, 'steps', 1);

    $you = friendStatsGet($this->me, $this->friend)->assertOk()->json('you');
    $stats = $this->getJson('/api/me/stats')->assertOk()->json();

    expect($you['matches'])->toBe(['played' => $stats['played'], 'best' => $stats['best'], 'average' => $stats['average']])
        ->and($you['matches']['played'])->toBe(2);

    foreach (FRIEND_STATS_KEYS as $key) {
        $single = $this->getJson("/api/single-games/{$key}")->assertOk()->json();
        expect($you['singles'][$key])->toBe(['max' => $single['max'], 'best' => $single['best']]);
    }
    expect($you['singles']['quickfire']['best'])->toBe(40);
});

it('counts the friend\'s ranked plays only and every play of the caller', function () {
    finishGameWithRightAnswers($this->friend, 3);
    friendStatsSingle($this->friend, 'quickfire', 4);
    Play::query()->where('user_id', $this->friend->id)->update(['ranked' => false]);

    $seen = friendStatsGet($this->me, $this->friend)->assertOk();
    expect($seen->json('friend.matches'))->toBe(['played' => 0, 'best' => null, 'average' => null])
        ->and($seen->json('friend.singles.quickfire.best'))->toBeNull();

    $own = friendStatsGet($this->friend, $this->me)->assertOk();
    expect($own->json('you.matches'))->toBe(['played' => 1, 'best' => 30, 'average' => 30.0])
        ->and($own->json('you.singles.quickfire.best'))->toBe(40);
});

it('counts the finished battles of the pair from the caller\'s side', function () {
    friendStatsDuel($this->me, $this->friend, 5, 2);       // win 50-20
    friendStatsDuel($this->me, $this->friend, 3, 3);       // draw 30-30
    friendStatsDuel($this->friend, $this->me, 4, 1);       // loss 10-40
    startDuel($this->me, $this->friend);
    app(VersusService::class)->forfeit($this->me);          // forfeit by me
    $disconnect = startDuel($this->me, $this->friend);
    app(DuelReferee::class)->declare($disconnect, DuelEndReason::Disconnect, $this->friend);   // friend left: my win

    $abandoned = startDuel($this->me, $this->friend);
    app(DuelReferee::class)->declare($abandoned, DuelEndReason::Abandoned);
    friendStatsDuel($this->me, $this->third, 6, 1);
    friendStatsDuel($this->friend, $this->third, 2, 5);
    startDuel($this->me, $this->friend);                    // running: not counted

    $mine = friendStatsGet($this->me, $this->friend)->assertOk()->json('versus');
    $theirs = friendStatsGet($this->friend, $this->me)->assertOk()->json('versus');

    expect($mine)->toBe(['played' => 5, 'won' => 2, 'drawn' => 1, 'lost' => 2])
        ->and($theirs)->toBe(['played' => 5, 'won' => 2, 'drawn' => 1, 'lost' => 2])
        ->and(array_keys($mine))->not->toContain('points');
});

it('mirrors won and lost for the other player', function () {
    friendStatsDuel($this->me, $this->friend, 5, 2);
    friendStatsDuel($this->me, $this->friend, 6, 1);

    expect(friendStatsGet($this->me, $this->friend)->json('versus'))->toBe(['played' => 2, 'won' => 2, 'drawn' => 0, 'lost' => 0])
        ->and(friendStatsGet($this->friend, $this->me)->json('versus'))->toBe(['played' => 2, 'won' => 0, 'drawn' => 0, 'lost' => 2]);
});

it('finds the friendship from either side of its row', function (bool $callerFirst) {
    $first = User::factory()->create();
    $second = User::factory()->create();
    [$caller, $other] = $callerFirst ? [$first, $second] : [$second, $first];
    friendStatsBefriend($caller, $other);

    expect(Friendship::query()->where($callerFirst ? 'user_one_id' : 'user_two_id', $caller->id)->exists())->toBeTrue();
    friendStatsGet($caller, $other)->assertOk()->assertJsonPath('friend.id', $other->id);
})->with(['caller is user_one' => [true], 'caller is user_two' => [false]]);

it('answers 404 Not a friend with one body for a stranger, an unknown id, yourself and a deleted account', function () {
    $soft = User::factory()->create(['name' => 'Cy Sweeper']);
    friendStatsBefriend($this->me, $soft);
    $soft->delete();
    $erased = User::factory()->create(['name' => 'Di Libero']);
    friendStatsBefriend($this->me, $erased);
    app(AccountDeleter::class)->delete($erased);

    $bodies = [];
    foreach ([$this->third->id, 999999, $this->me->id, $soft->id, $erased->id] as $id) {
        $response = friendStatsGet($this->me, $id)->assertNotFound();
        expect($response->json())->toBe(['message' => 'Not a friend.']);
        $bodies[] = $response->getContent();
    }

    expect(array_unique($bodies))->toHaveCount(1);
});

it('answers 401 without a session', function () {
    Auth::guard('web')->forgetUser();
    app('auth')->forgetGuards();

    $this->getJson("/api/friends/{$this->friend->id}/stats")->assertUnauthorized();
});

it('holds no email anywhere in the answer', function () {
    finishGameWithRightAnswers($this->friend, 2);
    friendStatsDuel($this->me, $this->friend, 4, 2);

    $response = friendStatsGet($this->me, $this->friend)->assertOk();

    expect(friendStatsKeys($response->json()))->not->toContain('email')
        ->and($response->getContent())->not->toContain('sam@example.com')
        ->and($response->getContent())->not->toContain('ana@example.com')
        ->and($response->getContent())->not->toContain('bo@example.com');
});
