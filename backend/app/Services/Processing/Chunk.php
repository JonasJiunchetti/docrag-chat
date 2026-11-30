<?php

namespace App\Services\Processing;

final readonly class Chunk
{
    public function __construct(
        public int $position,
        public string $content,
        public ?int $page,
    ) {}
}
