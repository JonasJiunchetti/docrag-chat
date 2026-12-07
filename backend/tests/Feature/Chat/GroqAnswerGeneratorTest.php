<?php

use App\Clients\GroqAnswerGenerator;
use App\DataTransferObjects\AnswerPrompt;
use App\DataTransferObjects\Exchange;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// The real Groq generator against a faked HTTP layer: no request ever leaves the test.

beforeEach(function () {
    config(['ai.providers.groq.key' => 'test-key', 'chat.answer_model' => 'openai/gpt-oss-120b']);
});

/**
 * A Chat Completions stream body, the way Groq sends it.
 *
 * @param  list<array<string, mixed>>  $chunks
 */
function groqStream(array $chunks): string
{
    $body = '';
    foreach ($chunks as $chunk) {
        $body .= 'data: '.json_encode($chunk)."\n\n";
    }

    return $body."data: [DONE]\n\n";
}

/**
 * @param  array<string, mixed>  $delta
 * @return array<string, mixed>
 */
function groqDelta(array $delta, ?string $finish = null): array
{
    return ['id' => 'chatcmpl-1', 'model' => 'openai/gpt-oss-120b', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]];
}

function groqPrompt(): AnswerPrompt
{
    return new AnswerPrompt('Answer only from the passages.', [new Exchange('Earlier question?', 'Earlier answer.')], "Passages:\n\n[1] (Doc.pdf)\nText.\n\nQuestion: Now?", []);
}

/** The exception a stream throws, or null. */
function failureOf(Generator $stream): ?Throwable
{
    try {
        drain($stream);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/**
 * Run the generator to its end.
 *
 * @return array{deltas: list<string>, tokens: int|null}
 */
function drain(Generator $stream): array
{
    $deltas = [];
    foreach ($stream as $delta) {
        $deltas[] = $delta;
    }

    return ['deltas' => $deltas, 'tokens' => $stream->getReturn()];
}

it('streams the text deltas, skips the reasoning and returns the tokens used', function () {
    Http::fake(['api.groq.com/*' => Http::response(groqStream([
        groqDelta(['role' => 'assistant', 'reasoning' => 'Thinking about it.']),
        groqDelta(['content' => 'You get ']),
        groqDelta(['content' => '25 days [1].']),
        groqDelta([], 'stop'),
        ['id' => 'chatcmpl-1', 'choices' => [], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 120, 'total_tokens' => 1020]],
    ]), 200, ['Content-Type' => 'text/event-stream'])]);

    $result = drain((new GroqAnswerGenerator)->stream(groqPrompt()));

    expect($result['deltas'])->toBe(['You get ', '25 days [1].'])
        ->and($result['tokens'])->toBe(1020);
});

it('sends the model, the output cap, the reasoning effort, the instructions and the history', function () {
    config(['chat.answer_max_output_tokens' => 800, 'chat.answer_reasoning_effort' => 'low']);
    Http::fake(['api.groq.com/*' => Http::response(groqStream([groqDelta(['content' => 'Hi.']), groqDelta([], 'stop')]), 200, ['Content-Type' => 'text/event-stream'])]);

    drain((new GroqAnswerGenerator)->stream(groqPrompt()));

    Http::assertSent(function (Request $request) {
        $body = $request->data();
        $messages = array_map(fn (array $m) => [$m['role'], is_string($m['content']) ? $m['content'] : json_encode($m['content'])], $body['messages']);

        return str_ends_with($request->url(), '/openai/v1/chat/completions')
            && $request->hasHeader('Authorization', 'Bearer test-key')
            && $body['model'] === 'openai/gpt-oss-120b'
            && $body['stream'] === true
            && $body['max_completion_tokens'] === 800
            && $body['reasoning_effort'] === 'low'
            && $messages[0] === ['system', 'Answer only from the passages.']
            && $messages[1] === ['user', 'Earlier question?']
            && $messages[2] === ['assistant', 'Earlier answer.']
            && $messages[3][0] === 'user' && str_contains($messages[3][1], 'Question: Now?');
    });
});

it('reports a rate limit or an outage as unavailable, with the status', function (int $status) {
    Http::fake(['api.groq.com/*' => Http::response(['error' => ['message' => 'Rate limit reached for org_secret']], $status)]);

    $failure = failureOf((new GroqAnswerGenerator)->stream(groqPrompt()));

    expect($failure)->toBeInstanceOf(AiProviderUnavailable::class);
    assert($failure instanceof AiProviderUnavailable);
    expect($failure->status)->toBe($status)
        ->and($failure->getMessage())->not->toContain('org_secret');
})->with([429, 500, 503]);

it('reports a rejected API key as misconfigured', function () {
    Http::fake(['api.groq.com/*' => Http::response(['error' => ['message' => 'Invalid API Key']], 401)]);

    $failure = failureOf((new GroqAnswerGenerator)->stream(groqPrompt()));

    expect($failure)->toBeInstanceOf(AiProviderMisconfigured::class);
    assert($failure instanceof AiProviderMisconfigured);
    expect($failure->status)->toBe(401);
});

it('reports an error sent inside the stream as unavailable', function () {
    Http::fake(['api.groq.com/*' => Http::response(groqStream([
        groqDelta(['content' => 'You get ']),
        ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Rate limit reached']],
    ]), 200, ['Content-Type' => 'text/event-stream'])]);

    $deltas = [];
    expect(function () use (&$deltas) {
        foreach ((new GroqAnswerGenerator)->stream(groqPrompt()) as $delta) {
            $deltas[] = $delta;
        }
    })->toThrow(AiProviderUnavailable::class);
    expect($deltas)->toBe(['You get ']);
});
