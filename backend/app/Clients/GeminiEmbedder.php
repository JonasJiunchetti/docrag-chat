<?php

namespace App\Clients;

use App\Clients\Concerns\ReadsProviderStatus;
use App\Contracts\Embedder;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Exceptions\DocumentProcessingFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use RuntimeException;
use Throwable;

class GeminiEmbedder implements Embedder
{
    use ReadsProviderStatus;

    public function embedDocuments(array $texts): array
    {
        try {
            return $this->embed($texts, 'RETRIEVAL_DOCUMENT');
        } catch (Throwable $e) {
            if ($this->isRejectedKey($e)) {
                // Retrying can't fix a wrong key, so this is an expected failure (no retry).
                throw new DocumentProcessingFailed('The embedding service rejected the API key. Ask the administrator to check it, then delete and upload again.', previous: $e);
            }

            throw $e;
        }
    }

    public function embedQuery(string $text): array
    {
        try {
            return $this->embed([$text], 'RETRIEVAL_QUERY')[0];
        } catch (Throwable $e) {
            if ($this->isRejectedKey($e)) {
                throw AiProviderMisconfigured::because($e, $this->providerStatus($e));
            }
            if ($this->isTemporary($e)) {
                throw AiProviderUnavailable::because($e, $this->providerStatus($e));
            }

            throw $e;
        }
    }

    /**
     * @param  list<string>  $texts
     * @return list<list<float>>
     */
    private function embed(array $texts, string $taskType): array
    {
        $response = Embeddings::for($texts)
            ->dimensions((int) config('documents.embedding_dimensions'))
            ->withProviderOptions(['taskType' => $taskType])
            ->generate('gemini', (string) config('documents.embedding_model'));

        $vectors = array_values($response->embeddings);
        if (count($vectors) !== count($texts)) {
            throw new RuntimeException('The embedding service returned '.count($vectors).' vectors for '.count($texts).' passages.');
        }

        return $vectors;
    }

    /**
     * Google answers a wrong key with 400 ("API key not valid") and a missing or
     * unauthorised one with 403 ("Permission denied"), never 401.
     */
    private function isRejectedKey(Throwable $e): bool
    {
        if ($e instanceof InvalidApiKeyException) {
            return true;
        }
        if (! $e instanceof RequestException) {
            return false;
        }

        $status = $e->response->status();
        $keyMessage = str_contains(strtolower((string) $e->response->json('error.message')), 'api key');

        return $status === 403 || ($status === 400 && $keyMessage);
    }

    /**
     * Rate limit, overload, 5xx or a network failure: worth trying again later, not now.
     */
    private function isTemporary(Throwable $e): bool
    {
        if ($e instanceof FailoverableException || $e instanceof ConnectionException) {
            return true;
        }

        return $e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError());
    }
}
