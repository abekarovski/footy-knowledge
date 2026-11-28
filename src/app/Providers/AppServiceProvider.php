<?php

namespace App\Providers;

use App\Game\Support\Dictionary;
use App\Support\AnswerMatcher;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AnswerMatcher::class);
        // One lexicon read per request (or job).
        $this->app->scoped(Dictionary::class);
    }

    public function boot(): void
    {
        JsonResource::withoutWrapping();
    }
}
