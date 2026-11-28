<?php

namespace App\Providers;

use App\Game\GameService;
use App\Game\Support\AnswerMatcher;
use App\Game\Support\AnswerNormalizer;
use App\Game\Support\Dictionary;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AnswerNormalizer::class);
        $this->app->singleton(AnswerMatcher::class);
        $this->app->singleton(Dictionary::class);
        $this->app->singleton(GameService::class);
    }

    public function boot(): void
    {
        JsonResource::withoutWrapping();
    }
}
