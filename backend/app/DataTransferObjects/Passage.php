<?php

namespace App\DataTransferObjects;

/**
 * A chunk found by retrieval, with what a citation needs. The score is the cosine similarity (0–1).
 */
final readonly class Passage
{
    public function __construct(public int $documentId, public string $documentName, public ?int $page, public int $position, public string $content, public float $score) {}

    /**
     * Similarity = 1 - cosine distance. Distance ranges 0–2, so opposite vectors would score below 0;
     * the score is clamped to 0–1.
     */
    public static function similarityFromDistance(float $distance): float
    {
        return max(0.0, min(1.0, 1.0 - $distance));
    }
}
