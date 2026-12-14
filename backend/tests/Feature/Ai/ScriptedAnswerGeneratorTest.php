<?php

use App\Clients\Fake\ScriptedAnswerGenerator;
use App\DataTransferObjects\AnswerPrompt;
use App\DataTransferObjects\Passage;
use App\Services\Chat\CitationParser;
use Illuminate\Support\Facades\Http;

/**
 * @param  list<Passage>  $passages
 * @return array{list<string>, int|null}
 */
function streamScripted(array $passages): array
{
    $stream = (new ScriptedAnswerGenerator)->stream(new AnswerPrompt('instructions', [], 'input', $passages));
    $deltas = iterator_to_array($stream, false);

    return [$deltas, $stream->getReturn()];
}

it('streams at least 3 deltas that quote the first sentence of passage 1 and end with [1]', function () {
    $passages = [
        new Passage(1, 'Policy', 2, 0, 'Refunds are paid within 30 days. Shipping is not refunded.', 0.9),
        new Passage(2, 'FAQ', null, 0, 'Another passage.', 0.8),
    ];

    [$deltas, $tokens] = streamScripted($passages);
    $text = implode('', $deltas);

    expect(count($deltas))->toBeGreaterThanOrEqual(3)
        ->and($text)->toContain('Refunds are paid within 30 days.')
        ->and($text)->not->toContain('Shipping is not refunded')
        ->and($text)->toEndWith('[1]')
        ->and($tokens)->toBeInt()->toBeGreaterThan(0);
});

it('produces an answer the citation parser accepts', function () {
    $passages = [new Passage(1, 'Policy', null, 0, 'Refunds are paid within 30 days.', 0.9)];

    [$deltas] = streamScripted($passages);

    expect((new CitationParser)->parse(implode('', $deltas), $passages)->citations)->toHaveCount(1);
});

it('streams a not-found sentence and no marker when there are no passages', function () {
    [$deltas, $tokens] = streamScripted([]);
    $text = implode('', $deltas);

    expect($text)->not->toBe('')
        ->and($text)->not->toMatch('/\[\d+\]/')
        ->and($tokens)->toBeInt();
});

it('makes no network call', function () {
    streamScripted([new Passage(1, 'Policy', null, 0, 'Refunds are paid within 30 days.', 0.9)]);

    Http::assertNothingSent();
});
