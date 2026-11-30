<?php

namespace App\Providers;

use App\Contracts\Embedder;
use App\Services\Embedding\GeminiEmbedder;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Embedder::class, GeminiEmbedder::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Password::defaults(fn () => Password::min(12));
    }
}
