<?php

namespace App\Services\Processing;

use App\Exceptions\DocumentProcessingFailed;

interface TextExtractor
{
    /**
     * @throws DocumentProcessingFailed when the file can't be parsed (message safe to show the admin)
     */
    public function extract(string $path): ExtractedText;
}
