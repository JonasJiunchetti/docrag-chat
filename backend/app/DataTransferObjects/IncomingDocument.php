<?php

namespace App\DataTransferObjects;

/**
 * An uploaded file as the document library needs it, free of any HTTP type.
 */
final readonly class IncomingDocument
{
    public function __construct(public string $path, public string $originalName, public string $extension, public string $mimeType, public int $size) {}
}
