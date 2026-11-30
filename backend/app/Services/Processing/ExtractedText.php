<?php

namespace App\Services\Processing;

/**
 * @param  bool  $paginated  true when form feeds in the text mark page boundaries (PDF)
 */
final readonly class ExtractedText
{
    public function __construct(
        public string $text,
        public bool $paginated = false,
        public ?int $pages = null,
    ) {}
}
