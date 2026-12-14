<?php

namespace App\Clients\Fake;

use App\Contracts\Embedder;

/**
 * Runtime stand-in for the Gemini embedder, bound when `ai.driver` is `fake` (specs/features/009).
 * A bag-of-words hashing embedder: each word of the text lands in one of `documents.embedding_dimensions`
 * buckets and the vector is scaled to unit length. Texts that share words score high, texts that share
 * none score near 0, and the same text always gives the same vector. It has no spy or failure API.
 */
class HashingEmbedder implements Embedder
{
    public function embedDocuments(array $texts): array
    {
        return array_map(fn (string $text) => $this->vector($text), $texts);
    }

    public function embedQuery(string $text): array
    {
        return $this->vector($text);
    }

    /**
     * @return list<float>
     */
    private function vector(string $text): array
    {
        $dimensions = max(1, (int) config('documents.embedding_dimensions'));
        $vector = array_fill(0, $dimensions, 0.0);

        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $matches);
        foreach ($matches[0] as $word) {
            $vector[crc32($word) % $dimensions] += 1.0;
        }

        $norm = sqrt(array_sum(array_map(fn (float $value) => $value * $value, $vector)));
        if ($norm === 0.0) {
            return $vector;
        }

        return array_map(fn (float $value) => $value / $norm, $vector);
    }
}
