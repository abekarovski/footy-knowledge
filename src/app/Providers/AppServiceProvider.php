<?php

namespace App\Providers;

use App\Auth\E2eGoogleProvider;
use App\Content\Wikidata\WikidataClient;
use App\Game\Support\Dictionary;
use App\Jobs\Versus\SweepActiveDuels;
use App\Support\AnswerMatcher;
use App\Versus\Presence;
use App\Versus\PresenceListener;
use App\Versus\ReverbPresence;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Reverb\Events\ChannelCreated;
use Laravel\Reverb\Events\ChannelRemoved;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AnswerMatcher::class);
        // One client per process, so every part of a Wikidata run shares its pacing.
        $this->app->singleton(WikidataClient::class);
        // One lexicon read per request (or job).
        $this->app->scoped(Dictionary::class);
        // Whether a player has a socket open: asked of the Reverb server (tests bind a fake).
        $this->app->singleton(Presence::class, ReverbPresence::class);
    }

    public function boot(): void
    {
        JsonResource::withoutWrapping();

        // POST /api/guest: 10 a minute per IP, whoever is signed in (throttle:10,1 would count a signed-in caller by id).
        RateLimiter::for('guest', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));

        // Versus: the realtime server (reverb:start) tells when a player's socket is created or removed. Registered here,
        // not in app/Listeners, which Laravel discovers on its own.
        $presence = new PresenceListener;
        Event::listen(ChannelCreated::class, fn (ChannelCreated $event) => $presence->channelCreated($event->channel->name()));
        Event::listen(ChannelRemoved::class, fn (ChannelRemoved $event) => $presence->channelRemoved($event->channel->name()));
        // After a (re)start of the realtime server every battle's players are checked again, so a deploy that drops the
        // sockets for a few seconds marks nobody away who reconnects.
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command !== 'reverb:start') {
                return;
            }
            try {
                SweepActiveDuels::dispatch()->delay(now()->addSeconds((int) config('versus.restart_check_seconds')));
            } catch (Throwable $e) {
                report($e);
            }
        });

        // Local only: a sign-in can come back with a stand-in profile instead of Google's (E2eGoogleProvider). Tests
        // run as testing, the servers as staging or production, so they all keep the real driver.
        if ($this->app->isLocal()) {
            Socialite::extend('google', fn () => Socialite::buildProvider(E2eGoogleProvider::class, (array) config('services.google')));
        }
    }
}
