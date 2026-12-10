<?php

namespace App\Providers;

use App\Clients\Fake\HashingEmbedder;
use App\Clients\Fake\ScriptedAnswerGenerator;
use App\Clients\GeminiEmbedder;
use App\Clients\GroqAnswerGenerator;
use App\Contracts\AnswerGenerator;
use App\Contracts\Embedder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $driver = config('ai.driver');

        if ($driver === 'fake' && $this->app->environment('production')) {
            throw new RuntimeException('AI_DRIVER=fake is not allowed when APP_ENV is production: the app would answer with fakes. Set AI_DRIVER=real.');
        }

        [$embedder, $generator] = match ($driver) {
            'real' => [GeminiEmbedder::class, GroqAnswerGenerator::class],
            'fake' => [HashingEmbedder::class, ScriptedAnswerGenerator::class],
            default => throw new InvalidArgumentException('Unknown AI_DRIVER "'.(is_scalar($driver) ? $driver : gettype($driver)).'". Allowed values: real, fake.'),
        };

        $this->app->bind(Embedder::class, $embedder);
        $this->app->bind(AnswerGenerator::class, $generator);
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
