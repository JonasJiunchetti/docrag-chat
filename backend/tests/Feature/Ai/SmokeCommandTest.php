<?php

use App\Contracts\AnswerGenerator;
use App\Contracts\Embedder;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Services\ProviderSmokeCheck;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\FakeAnswerGenerator;
use Tests\Support\FakeEmbedder;

/**
 * Run ai:smoke against the given doubles and return the exit code and the printed lines.
 *
 * @return array{int, list<string>}
 */
function runSmoke(?Embedder $embedder = null, ?AnswerGenerator $generator = null): array
{
    app()->instance(Embedder::class, $embedder ?? new FakeEmbedder);
    app()->instance(AnswerGenerator::class, $generator ?? (new FakeAnswerGenerator)->answersWith('The refund window is ', '30 days. ', '[1]'));

    // The command and its service are built on first use, so they must see the doubles above.
    app()->forgetInstance(ProviderSmokeCheck::class);
    $code = Artisan::call('ai:smoke');
    $lines = array_values(array_filter(array_map('trim', explode("\n", Artisan::output()))));

    return [$code, $lines];
}

it('prints 4 PASS lines and exits 0 when the providers behave', function () {
    [$code, $lines] = runSmoke();

    expect($code)->toBe(0)
        ->and($lines)->toHaveCount(4)
        ->and(array_filter($lines, fn (string $line) => str_starts_with($line, 'PASS')))->toHaveCount(4);
});

it('sends only the fixed text and the fixed question', function () {
    $embedder = new FakeEmbedder;
    $generator = (new FakeAnswerGenerator)->answersWith('The refund window is 30 days. ', '[1]');

    runSmoke($embedder, $generator);

    expect($embedder->calls)->toBe([['The refund window is 30 days.']])
        ->and($embedder->queries)->toBe(['What is the refund window?'])
        ->and($generator->prompts)->toHaveCount(1)
        ->and($generator->prompts[0]->input)->toContain('The refund window is 30 days.', 'What is the refund window?');
});

it('fails the embedding checks when the vector has the wrong dimension', function () {
    $wrong = new class implements Embedder
    {
        public function embedDocuments(array $texts): array
        {
            return array_map(fn () => [0.1, 0.2, 0.3], $texts);
        }

        public function embedQuery(string $text): array
        {
            return [0.1, 0.2, 0.3];
        }
    };

    [$code, $lines] = runSmoke($wrong);

    expect($code)->not->toBe(0)
        ->and($lines[0])->toStartWith('FAIL embedDocuments')->toContain('expected 768 dimensions, got 3')
        ->and($lines[1])->toStartWith('FAIL embedQuery')
        ->and($lines[2])->toStartWith('PASS');
});

it('fails with the readable message when the generator throws AiProviderMisconfigured', function () {
    $generator = (new FakeAnswerGenerator)->failsWith(AiProviderMisconfigured::because(new RuntimeException('secret-key-123 rejected')));

    [$code, $lines] = runSmoke(generator: $generator);
    $output = implode("\n", $lines);

    expect($code)->not->toBe(0)
        ->and($lines[2])->toStartWith('FAIL stream answer')->toContain('The AI service is not configured correctly')
        ->and($lines[3])->toStartWith('FAIL citation')
        ->and($output)->not->toContain('secret-key-123')
        ->and($output)->not->toContain('#0');
});

it('fails with the readable message when the embedder is unavailable', function () {
    $embedder = (new FakeEmbedder)->alwaysFailWith(AiProviderUnavailable::because(new RuntimeException('429')));

    [$code, $lines] = runSmoke($embedder);

    expect($code)->not->toBe(0)
        ->and($lines[0])->toStartWith('FAIL embedDocuments')->toContain('temporarily unavailable')
        ->and($lines[1])->toStartWith('FAIL embedQuery');
});

it('reports an unknown failure by class only, never its message', function () {
    $embedder = (new FakeEmbedder)->alwaysFailWith(new LogicException('Bearer secret-key-123'));

    [$code, $lines] = runSmoke($embedder);

    expect($code)->not->toBe(0)
        ->and($lines[0])->toContain('LogicException')
        ->and(implode("\n", $lines))->not->toContain('secret-key-123');
});

it('fails the citation check when the answer cites nothing', function () {
    [$code, $lines] = runSmoke(generator: (new FakeAnswerGenerator)->answersWith('The refund window ', 'is 30 days.'));

    expect($code)->not->toBe(0)
        ->and($lines[2])->toStartWith('PASS stream answer')
        ->and($lines[3])->toStartWith('FAIL citation');
});

it('fails the stream check when the answer is empty', function () {
    [$code, $lines] = runSmoke(generator: (new FakeAnswerGenerator)->answersWith('', ' '));

    expect($code)->not->toBe(0)
        ->and($lines[2])->toStartWith('FAIL stream answer')->toContain('empty');
});

it('refuses to run when the driver is fake, without calling anything', function () {
    config(['ai.driver' => 'fake']);
    $embedder = new FakeEmbedder;
    $generator = new FakeAnswerGenerator;

    [$code, $lines] = runSmoke($embedder, $generator);

    expect($code)->not->toBe(0)
        ->and(implode("\n", $lines))->toContain('AI_DRIVER')
        ->and($embedder->calls)->toBe([])
        ->and($embedder->queries)->toBe([])
        ->and($generator->prompts)->toBe([]);
});
