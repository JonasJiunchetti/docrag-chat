<?php

use App\Clients\Fake\HashingEmbedder;

function cosine(array $a, array $b): float
{
    return array_sum(array_map(fn (float $x, float $y) => $x * $y, $a, $b));
}

it('gives the same vector for the same text', function () {
    $embedder = new HashingEmbedder;

    expect($embedder->embedQuery('What is the refund window?'))->toBe($embedder->embedQuery('What is the refund window?'))
        ->and($embedder->embedDocuments(['Refunds take 30 days.']))->toBe($embedder->embedDocuments(['Refunds take 30 days.']));
});

it('returns one vector per text, in order, with the configured dimensions', function () {
    $embedder = new HashingEmbedder;
    $vectors = $embedder->embedDocuments(['alpha beta', 'gamma', 'delta epsilon zeta']);

    expect($vectors)->toHaveCount(3)
        ->and($vectors[1])->toBe($embedder->embedQuery('gamma'))
        ->and($vectors[2])->toBe($embedder->embedQuery('delta epsilon zeta'));

    foreach ($vectors as $vector) {
        expect($vector)->toHaveCount((int) config('documents.embedding_dimensions'))
            ->and($vector)->each->toBeFloat();
    }
});

it('returns no vector for no text', function () {
    expect((new HashingEmbedder)->embedDocuments([]))->toBe([]);
});

it('scales vectors to unit length', function () {
    $vector = (new HashingEmbedder)->embedQuery('The refund window is 30 days.');

    expect(sqrt(array_sum(array_map(fn (float $x) => $x * $x, $vector))))->toEqualWithDelta(1.0, 1e-9);
});

it('ignores case and punctuation and keeps Unicode letters', function () {
    $embedder = new HashingEmbedder;

    expect($embedder->embedQuery('Refund, WINDOW!'))->toBe($embedder->embedQuery('refund window'))
        ->and($embedder->embedQuery('Prazo de devolução'))->not->toBe($embedder->embedQuery('Prazo de devolucao'));
});

it('scores a question that shares most of its words with a short chunk above the retrieval threshold', function () {
    $embedder = new HashingEmbedder;

    $score = cosine($embedder->embedDocuments(['The refund window is 30 days.'])[0], $embedder->embedQuery('What is the refund window?'));

    expect($score)->toBeGreaterThan((float) config('chat.retrieval_min_similarity'));
});

it('scores a question with no shared words below the retrieval threshold', function () {
    $embedder = new HashingEmbedder;

    $score = cosine($embedder->embedDocuments(['The refund window is 30 days.'])[0], $embedder->embedQuery('How do I reset my password?'));

    expect($score)->toBeLessThan((float) config('chat.retrieval_min_similarity'));
});
