<?php

use App\Clients\GeminiEmbedder;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Exceptions\DocumentProcessingFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\RateLimitedException;

// The real Gemini embedder against a faked HTTP layer: no request ever leaves the test.

beforeEach(function () {
    config(['ai.providers.gemini.key' => 'test-key']);
});

it('asks Gemini for 768-dimension retrieval-document embeddings in one batch', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
        'embeddings' => [['values' => array_fill(0, 768, 0.5)], ['values' => array_fill(0, 768, 0.25)]],
    ])]);

    $vectors = (new GeminiEmbedder)->embedDocuments(['first passage', 'second passage']);

    expect($vectors)->toHaveCount(2)->and($vectors[0])->toHaveCount(768)->and($vectors[1][0])->toBe(0.25);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) {
        $requests = $request->data()['requests'];

        return str_contains($request->url(), 'models/gemini-embedding-001:batchEmbedContents')
            && count($requests) === 2
            && $requests[0]['taskType'] === 'RETRIEVAL_DOCUMENT'
            && $requests[0]['outputDimensionality'] === 768
            && $requests[1]['content']['parts'][0]['text'] === 'second passage';
    });
});

it('lets a rate limit through so the queue retries it', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Quota exceeded']], 429)]);

    expect(fn () => (new GeminiEmbedder)->embedDocuments(['text']))->toThrow(RateLimitedException::class);
});

it('treats a rejected API key as an expected failure, not a retry', function (int $status) {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid. Please pass a valid API key.']], $status)]);

    expect(fn () => (new GeminiEmbedder)->embedDocuments(['text']))
        ->toThrow(DocumentProcessingFailed::class, 'rejected the API key');
})->with([400, 401, 403]);

it('treats a 403 without any key wording as a rejected key too', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Permission denied on the service.']], 403)]);

    expect(fn () => (new GeminiEmbedder)->embedDocuments(['text']))
        ->toThrow(DocumentProcessingFailed::class, 'rejected the API key');
});

it('does not blame the key for an unrelated 400', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Request payload is malformed.']], 400)]);

    expect(fn () => (new GeminiEmbedder)->embedDocuments(['text']))
        ->toThrow(RequestException::class);
});

it('fails when the provider returns fewer vectors than passages', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['embeddings' => [['values' => [0.1]]]])]);

    expect(fn () => (new GeminiEmbedder)->embedDocuments(['one', 'two']))->toThrow(RuntimeException::class);
});

it('embeds a question as one 768-dimension retrieval-query vector', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
        'embeddings' => [['values' => array_fill(0, 768, 0.5)]],
    ])]);

    $vector = (new GeminiEmbedder)->embedQuery('How many holidays do I get?');

    expect($vector)->toHaveCount(768)->and($vector[0])->toBe(0.5);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) {
        $requests = $request->data()['requests'];

        return str_contains($request->url(), 'models/gemini-embedding-001:batchEmbedContents')
            && count($requests) === 1
            && $requests[0]['taskType'] === 'RETRIEVAL_QUERY'
            && $requests[0]['outputDimensionality'] === 768
            && $requests[0]['content']['parts'][0]['text'] === 'How many holidays do I get?';
    });
});

it('maps a temporary failure while embedding a question to the unavailable exception, without retrying', function (int $status) {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Try later']], $status)]);

    expect(fn () => (new GeminiEmbedder)->embedQuery('question'))
        ->toThrow(AiProviderUnavailable::class, 'temporarily unavailable');

    Http::assertSentCount(1);
})->with([429, 500, 503]);

it('maps a network failure while embedding a question to the unavailable exception', function () {
    Http::fake(fn () => throw new ConnectionException('Connection timed out'));

    expect(fn () => (new GeminiEmbedder)->embedQuery('question'))->toThrow(AiProviderUnavailable::class);
});

it('maps a rejected key while embedding a question to the misconfigured exception', function (int $status) {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid. Please pass a valid API key.']], $status)]);

    expect(fn () => (new GeminiEmbedder)->embedQuery('question'))
        ->toThrow(AiProviderMisconfigured::class, 'not configured correctly');
})->with([400, 401, 403]);
