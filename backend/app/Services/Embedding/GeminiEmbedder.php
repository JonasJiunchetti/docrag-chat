<?php

namespace App\Services\Embedding;

use App\Contracts\Embedder;
use App\Exceptions\DocumentProcessingFailed;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use RuntimeException;
use Throwable;

class GeminiEmbedder implements Embedder
{
    public function embedDocuments(array $texts): array
    {
        $dimensions = (int) config('documents.embedding_dimensions');

        try {
            $response = Embeddings::for($texts)
                ->dimensions($dimensions)
                ->withProviderOptions(['taskType' => 'RETRIEVAL_DOCUMENT'])
                ->generate('gemini', (string) config('documents.embedding_model'));
        } catch (InvalidApiKeyException $e) {
            throw $this->badKey($e);
        } catch (RequestException $e) {
            // Google answers a wrong key with 400 ("API key not valid") and a missing or
            // unauthorised one with 403 ("Permission denied"), never 401. Neither is retryable.
            $status = $e->response->status();
            $keyMessage = str_contains(strtolower((string) $e->response->json('error.message')), 'api key');
            if ($status === 403 || ($status === 400 && $keyMessage)) {
                throw $this->badKey($e);
            }

            throw $e;
        }

        $vectors = array_values($response->embeddings);
        if (count($vectors) !== count($texts)) {
            throw new RuntimeException('The embedding service returned '.count($vectors).' vectors for '.count($texts).' passages.');
        }

        return $vectors;
    }

    /**
     * Retrying can't fix a wrong key, so this is an expected failure (no retry).
     */
    private function badKey(Throwable $cause): DocumentProcessingFailed
    {
        return new DocumentProcessingFailed(
            'The embedding service rejected the API key. Ask the administrator to check it, then delete and upload again.',
            previous: $cause,
        );
    }
}
