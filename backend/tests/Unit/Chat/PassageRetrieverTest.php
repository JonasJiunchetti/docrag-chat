<?php

use App\DataTransferObjects\Passage;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Repositories\DocumentRepository;
use App\Services\PassageRetriever;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeEmbedder;
use Tests\TestCase;

covers(PassageRetriever::class);

// The threshold filter, without a database: the repository returns the nearest chunks, the service drops weak ones.
uses(TestCase::class);

function passageScoring(float $score, int $position = 0): Passage
{
    return new Passage(1, 'Doc.pdf', null, $position, 'text', $score);
}

it('keeps passages at or above min_similarity and drops the rest, preserving order', function () {
    config(['chat.retrieval_top_k' => 4, 'chat.retrieval_min_similarity' => 0.55]);
    $repository = Mockery::mock(DocumentRepository::class);
    $repository->shouldReceive('nearestReadyChunks')->once()->withArgs(fn (array $vector, int $limit) => $limit === 4)->andReturn([
        passageScoring(0.9, 0), passageScoring(0.55, 1), passageScoring(0.5499, 2), passageScoring(0.1, 3),
    ]);

    $passages = (new PassageRetriever(new FakeEmbedder, $repository))->retrieve('question');

    expect(array_map(fn (Passage $p) => $p->position, $passages))->toBe([0, 1]);
});

it('returns nothing when every passage is below min_similarity', function () {
    config(['chat.retrieval_min_similarity' => 0.95]);
    $repository = Mockery::mock(DocumentRepository::class);
    $repository->shouldReceive('nearestReadyChunks')->andReturn([passageScoring(0.94)]);

    expect((new PassageRetriever(new FakeEmbedder, $repository))->retrieve('question'))->toBe([]);
});

it('returns a list even when the first nearest chunk is dropped', function () {
    config(['chat.retrieval_min_similarity' => 0.5]);
    $repository = Mockery::mock(DocumentRepository::class);
    $repository->shouldReceive('nearestReadyChunks')->andReturn([passageScoring(0.2, 0), passageScoring(0.9, 1)]);

    $passages = (new PassageRetriever(new FakeEmbedder, $repository))->retrieve('question');

    expect(array_keys($passages))->toBe([0])
        ->and($passages[0]->position)->toBe(1);
});

it('reads top_k and min_similarity as numbers even when the config holds strings', function () {
    config(['chat.retrieval_top_k' => '7', 'chat.retrieval_min_similarity' => '0.5']);
    $repository = Mockery::mock(DocumentRepository::class);
    $repository->shouldReceive('nearestReadyChunks')->once()->withArgs(fn (array $vector, int $limit) => $limit === 7)->andReturn([passageScoring(0.6)]);

    expect((new PassageRetriever(new FakeEmbedder, $repository))->retrieve('question'))->toHaveCount(1);
});

it('logs counts, the top score and the duration, nothing else', function () {
    Log::spy();
    config(['chat.retrieval_min_similarity' => 0.5]);
    $repository = Mockery::mock(DocumentRepository::class);
    $repository->shouldReceive('nearestReadyChunks')->andReturn([passageScoring(0.91234567, 0), passageScoring(0.8, 1), passageScoring(0.1, 2)]);

    (new PassageRetriever(new FakeEmbedder, $repository))->retrieve('a private question');

    Log::shouldHaveReceived('info')->once()->with('chat.retrieval.finished', Mockery::on(fn (array $context) => array_keys($context) === ['passages', 'top_score', 'duration_ms']
            && $context['passages'] === 2
            && $context['top_score'] === 0.9123
            && is_int($context['duration_ms'])
            && $context['duration_ms'] >= 0
            && $context['duration_ms'] < 1000, ));
});

it('logs no top score when nothing is relevant', function () {
    Log::spy();
    config(['chat.retrieval_min_similarity' => 0.95]);
    $repository = Mockery::mock(DocumentRepository::class);
    $repository->shouldReceive('nearestReadyChunks')->andReturn([passageScoring(0.5)]);

    (new PassageRetriever(new FakeEmbedder, $repository))->retrieve('question');

    Log::shouldHaveReceived('info')->once()->with('chat.retrieval.finished', Mockery::on(fn (array $context) => $context['passages'] === 0 && $context['top_score'] === null && array_key_exists('duration_ms', $context)));
});

it('logs a warning and rethrows when the provider fails, without searching', function (string $class) {
    $failure = $class::because(new RuntimeException('provider said no'), 503);
    Log::spy();
    $repository = Mockery::mock(DocumentRepository::class);
    $repository->shouldNotReceive('nearestReadyChunks');
    $embedder = (new FakeEmbedder)->alwaysFailWith($failure);

    expect(fn () => (new PassageRetriever($embedder, $repository))->retrieve('question'))->toThrow($class);

    Log::shouldHaveReceived('warning')->once()->with('chat.retrieval.failed', Mockery::on(fn (array $context) => array_keys($context) === ['error', 'status', 'duration_ms']
            && $context['error'] === class_basename($class)
            && $context['status'] === 503
            && is_int($context['duration_ms'])
            && $context['duration_ms'] >= 0
            && $context['duration_ms'] < 1000, ));
    Log::shouldNotHaveReceived('info');
})->with([
    'unavailable' => [AiProviderUnavailable::class],
    'misconfigured' => [AiProviderMisconfigured::class],
]);
