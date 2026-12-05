<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
});

it('creates a guest, signs it in with the remember cookie and answers 201', function () {
    $response = $this->postJson('/api/guest')
        ->assertCreated()
        ->assertJsonPath('user.guest', true)
        ->assertJsonPath('user.name', '')
        ->assertJsonPath('user.email', null)
        ->assertJsonPath('user.has_password', false)
        ->assertJsonMissingPath('user.password')
        ->assertCookie(Auth::guard('web')->getRecallerName());

    $guest = User::query()->sole();
    expect($guest->id)->toBe($response->json('user.id'))
        ->and($guest->guest)->toBeTrue()
        ->and($guest->name)->toBe('')
        ->and($guest->email)->toBeNull()
        ->and($guest->password)->toBeNull()
        ->and($guest->email_verified_at)->toBeNull()
        ->and($guest->remember_token)->not->toBeNull()
        ->and($guest->last_seen_at)->not->toBeNull();
    $this->assertAuthenticatedAs($guest, 'web');
});

it('answers 200 with the same guest on a second call and creates nothing', function () {
    $id = $this->postJson('/api/guest')->assertCreated()->json('user.id');

    $this->postJson('/api/guest')->assertOk()->assertJsonPath('user.id', $id)->assertJsonPath('user.guest', true);

    expect(User::query()->count())->toBe(1);
});

it('answers 200 with its own user to an account and creates nothing', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/api/guest')
        ->assertOk()
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.guest', false)
        ->assertJsonPath('user.email', $user->email);

    expect(User::query()->count())->toBe(1);
});

it('allows 10 calls a minute from one IP, whoever is signed in', function () {
    $this->postJson('/api/guest')->assertCreated();
    foreach (range(2, 10) as $_) {
        $this->postJson('/api/guest')->assertOk();
    }

    $this->postJson('/api/guest')->assertTooManyRequests();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson('/api/guest')->assertOk();
});

it('refuses the 11th new browser of one IP within a minute', function () {
    $newBrowser = function () {
        app('auth')->forgetGuards();
        $this->flushSession();

        return $this->postJson('/api/guest');
    };
    foreach (range(1, 10) as $_) {
        $newBrowser()->assertCreated();
    }

    $newBrowser()->assertTooManyRequests();
    expect(User::query()->count())->toBe(10);
});

it('says on auth/me whether the player is a guest', function (bool $guest) {
    $user = $guest ? User::factory()->guest()->create() : User::factory()->create();

    $this->actingAs($user, 'web')->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('user.guest', $guest)
        ->assertJsonPath('user.email', $user->email);
})->with(['a guest' => true, 'an account' => false]);
