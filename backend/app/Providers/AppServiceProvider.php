<?php

namespace App\Providers;

use App\Clients\GeminiEmbedder;
use App\Clients\GroqAnswerGenerator;
use App\Contracts\AnswerGenerator;
use App\Contracts\Embedder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        $this->app->bind(AnswerGenerator::class, GroqAnswerGenerator::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Password::defaults(fn () => Password::min(12));

        // Questions per user, counted before any provider is called (F006 FR-9).
        RateLimiter::for('chat-questions', fn (Request $request) => Limit::perMinute((int) config('chat.questions_per_minute'))
            ->by((string) $request->user()?->id)
            ->response(fn () => response()->json(['message' => "You're asking too fast. Wait a moment and try again."], 429)));
    }
}
