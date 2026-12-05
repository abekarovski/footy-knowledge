<?php

use App\Models\User;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));
});

/** A request of the user as a browser sends it: the player is read from the database again. */
function guestSeenRequest(User $user, string $uri = '/api/auth/me'): User
{
    test()->actingAs($user->fresh())->getJson($uri);

    return $user->fresh();
}

it('stamps a guest on its request, at most once an hour, without touching updated_at', function () {
    $guest = User::factory()->guest()->create(['last_seen_at' => null]);
    $updated = $guest->fresh()->updated_at->toDateTimeString();

    $this->travelTo(Carbon::parse('2026-12-05 11:00:00'));
    expect(guestSeenRequest($guest)->last_seen_at?->toDateTimeString())->toBe('2026-12-05 11:00:00');

    $this->travelTo(Carbon::parse('2026-12-05 11:30:00'));
    expect(guestSeenRequest($guest)->last_seen_at?->toDateTimeString())->toBe('2026-12-05 11:00:00');

    $this->travelTo(Carbon::parse('2026-12-05 12:00:01'));
    $row = guestSeenRequest($guest);
    expect($row->last_seen_at?->toDateTimeString())->toBe('2026-12-05 12:00:01')
        ->and($row->updated_at->toDateTimeString())->toBe($updated);
});

it('stamps a guest on a refused request too', function () {
    $guest = User::factory()->guest()->create(['last_seen_at' => now()->subDays(20)]);

    expect(guestSeenRequest($guest, '/api/friends')->last_seen_at?->toDateTimeString())->toBe('2026-12-05 10:00:00');
});

it('never stamps an account', function () {
    $user = User::factory()->create();

    expect(guestSeenRequest($user)->last_seen_at)->toBeNull();
});
