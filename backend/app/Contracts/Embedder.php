<?php

namespace App\Contracts;

/**
 * Turns passages into vectors. The only seam to the embedding provider, so M4 can swap in a local model
 * (docs/foundations.md Part B "Embeddings").
 */
interface Embedder
{
    /**
     * Embed document passages (the provider's retrieval-document task type).
     *
     * @param  list<string>  $texts
     * @return list<list<float>> one vector per text, in the same order
     *
     * @throws \Throwable when the provider fails temporarily (rate limit, 5xx, network); the queue retries
     */
    public function embedDocuments(array $texts): array;
}
