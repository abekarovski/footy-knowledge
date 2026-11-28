<?php

namespace App\Providers;

use App\Support\AnswerMatcher;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AnswerMatcher::class);
    }

    public function boot(): void
    {
        JsonResource::withoutWrapping();
    }
}
