<?php

namespace App\Services;

use App\Contracts\Embedder;
use App\DataTransferObjects\Passage;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Repositories\DocumentRepository;
use Illuminate\Support\Facades\Log;

/**
 * Finds the passages most likely to answer a question (specs/architecture.md "Retrieval").
 * An empty result means nothing in the library is relevant enough; it is not an error.
 * Logs counts, scores and duration only, never the question, the passages or the vector.
 */
class PassageRetriever
{
    public function __construct(private readonly Embedder $embedder, private readonly DocumentRepository $documents) {}

    /**
     * @return list<Passage> at most `chat.retrieval_top_k`, highest score first, none below `chat.retrieval_min_similarity`
     *
     * @throws AiProviderUnavailable when embedding the question fails temporarily
     * @throws AiProviderMisconfigured when the embedding provider rejects the API key
     */
    public function retrieve(string $searchText): array
    {
        $started = hrtime(true);

        try {
            $vector = $this->embedder->embedQuery($searchText);
        } catch (AiProviderUnavailable|AiProviderMisconfigured $e) {
            Log::warning('chat.retrieval.failed', ['error' => class_basename($e), 'status' => $e->status, 'duration_ms' => $this->since($started)]);

            throw $e;
        }

        $minSimilarity = (float) config('chat.retrieval_min_similarity');
        $nearest = $this->documents->nearestReadyChunks($vector, (int) config('chat.retrieval_top_k'));
        $passages = array_values(array_filter($nearest, fn (Passage $passage) => $passage->score >= $minSimilarity));

        Log::info('chat.retrieval.finished', [
            'passages' => count($passages),
            'top_score' => $passages === [] ? null : round($passages[0]->score, 4),
            'duration_ms' => $this->since($started),
        ]);

        return $passages;
    }

    private function since(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
