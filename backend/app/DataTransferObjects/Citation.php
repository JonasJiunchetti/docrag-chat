<?php

namespace App\DataTransferObjects;

/**
 * A cited passage, as saved with the answer (a snapshot that outlives the document).
 */
final readonly class Citation
{
    public function __construct(public int $number, public int $documentId, public string $documentName, public ?int $page, public string $content) {}
}
