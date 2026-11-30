<?php

namespace App\Services\Processing;

use App\DataTransferObjects\ExtractedText;
use App\Exceptions\DocumentProcessingFailed;

/**
 * TXT and Markdown: UTF-8 text, kept as-is (Markdown syntax is harmless in passages).
 */
class PlainTextExtractor implements TextExtractor
{
    public function extract(string $path): ExtractedText
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new DocumentProcessingFailed('The stored file could not be read. Delete and upload again.');
        }

        // A UTF-8 byte order mark is not content.
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new DocumentProcessingFailed('This file is not valid UTF-8 text. Save it as UTF-8 and upload again.');
        }

        return new ExtractedText($text);
    }
}
