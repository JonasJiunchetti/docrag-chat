<?php

use App\Clients\Fake\HashingEmbedder;
use App\Clients\Fake\ScriptedAnswerGenerator;
use App\Clients\GeminiEmbedder;
use App\Clients\GroqAnswerGenerator;
use App\Contracts\AnswerGenerator;
use App\Contracts\Embedder;
use App\Providers\AppServiceProvider;

/**
 * Boot the container's AI bindings again with the given driver and environment, the way a fresh
 * boot of the app would. Pest's own bindings (tests/TestCase.php) are replaced by this.
 */
function bootAiBindings(?string $driver, string $environment = 'local'): void
{
    config(['ai.driver' => $driver]);
    app()['env'] = $environment;

    (new AppServiceProvider(app()))->register();
}

it('reads AI_DRIVER and defaults to real', function () {
    expect(config('ai.driver'))->toBe('real');
});

it('binds the real clients when the driver is real', function () {
    bootAiBindings('real');

    expect(app(Embedder::class))->toBeInstanceOf(GeminiEmbedder::class)
        ->and(app(AnswerGenerator::class))->toBeInstanceOf(GroqAnswerGenerator::class);
});

it('binds the runtime fakes when the driver is fake', function () {
    bootAiBindings('fake');

    expect(app(Embedder::class))->toBeInstanceOf(HashingEmbedder::class)
        ->and(app(AnswerGenerator::class))->toBeInstanceOf(ScriptedAnswerGenerator::class);
});

it('stops the boot when the driver is fake in production', function () {
    bootAiBindings('fake', 'production');
})->throws(RuntimeException::class, 'AI_DRIVER=fake is not allowed when APP_ENV is production');

it('allows the real driver in production', function () {
    bootAiBindings('real', 'production');

    expect(app(Embedder::class))->toBeInstanceOf(GeminiEmbedder::class);
});

it('stops the boot on an unknown driver and names the allowed values', function () {
    bootAiBindings('banana');
})->throws(InvalidArgumentException::class, 'Allowed values: real, fake.');

it('names the unknown value in the error', function () {
    bootAiBindings('banana');
})->throws(InvalidArgumentException::class, '"banana"');
