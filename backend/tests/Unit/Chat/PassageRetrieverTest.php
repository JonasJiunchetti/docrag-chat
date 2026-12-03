<?php

use App\DataTransferObjects\Passage;
use App\Repositories\DocumentRepository;
use App\Services\PassageRetriever;
use Tests\Support\FakeEmbedder;
use Tests\TestCase;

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
