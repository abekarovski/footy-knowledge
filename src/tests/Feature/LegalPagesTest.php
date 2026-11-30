<?php

use App\Models\User;

// /privacy and /terms are public pages of the SPA (Google's OAuth review needs them without a login): the server
// answers 200 with the shell for a guest and for a signed-in player.

beforeEach(function () {
    // The page is the SPA shell; the built assets don't matter here.
    $this->withoutVite();
});

it('serves the SPA on the legal pages to a guest', function (string $path) {
    $this->get($path)->assertOk()->assertSee('<div id="app">', false);
})->with(['/privacy', '/terms']);

it('serves the SPA on the legal pages to a signed-in player', function (string $path) {
    $this->actingAs(User::factory()->create())->get($path)->assertOk()->assertSee('<div id="app">', false);
})->with(['/privacy', '/terms']);
