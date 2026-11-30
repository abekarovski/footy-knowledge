<?php

namespace App\Providers;

use App\Auth\E2eGoogleProvider;
use App\Content\Wikidata\WikidataClient;
use App\Game\Support\Dictionary;
use App\Support\AnswerMatcher;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Facades\Socialite;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AnswerMatcher::class);
        // One client per process, so every part of a Wikidata run shares its pacing.
        $this->app->singleton(WikidataClient::class);
        // One lexicon read per request (or job).
        $this->app->scoped(Dictionary::class);
    }

    public function boot(): void
    {
        JsonResource::withoutWrapping();

        // Local only: the browser tests sign in through a stubbed Google page (E2eGoogleProvider). Tests run as
        // testing, the servers as staging or production, so they all keep the real driver.
        if ($this->app->isLocal()) {
            Socialite::extend('google', fn () => Socialite::buildProvider(E2eGoogleProvider::class, (array) config('services.google')));
        }
    }
}
